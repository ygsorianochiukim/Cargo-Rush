import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { catchError, finalize, forkJoin, map, Observable, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CustomerFuelPreferenceResult, CustomerRate, TruckCategory, TruckSize } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { Confirm } from '../../shared/confirm';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { saveDownload } from '../../shared/save-file';
import { SearchPicker } from '../../shared/search-picker';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { CdiRateTable } from './cdi-rate-table';
import { CustomerFuelPreferencePanel } from './customer-fuel-preference';
import { DefaultPricing } from './default-pricing';
import { PricingPage } from './pricing.page';
import { QuotationsWorkspace } from './quotations-workspace';

interface RateGroup {
  id: string;
  label: string;
  bandName?: string;
  range?: string;
  minKm: number;
  destination: boolean;
  rows: { rate: CustomerRate; label: string }[];
}

const FIXED_RATES = 'fixed';
const ROUTE_RATES = 'route';
const UNGROUPED_RATES = 'ungrouped';
const rateGroupOrder = new Intl.Collator(undefined, { numeric: true });

@Component({
  selector: 'app-customer-pricing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MoneyInput,
    Card, CdiRateTable, CustomerFuelPreferencePanel, DefaultPricing, ErrorState, Field, PricingPage, QuotationsWorkspace,
    ReactiveFormsModule, RouterLink, SearchPicker, SkeletonRows,
  ],
  templateUrl: './customer-pricing.page.html',
})
export class CustomerPricingPage {
  private readonly pricing = inject(PricingService);
  private readonly rateCards = inject(RateCardService);
  private readonly identity = inject(IdentityService);
  private readonly confirm = inject(Confirm);
  private readonly destroy = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);

  protected readonly fmt = fmt;
  protected readonly canManage = computed(() => this.identity.can('pricing.manage'));
  protected readonly customerPricingEnabled = computed(() => this.identity.customerPricingEnabled?.() === true);
  protected readonly rateCardHome = this.route.snapshot?.data['rateCardHome'] === true;
  protected readonly canSwitchRateCard = computed(() => this.customerPricingEnabled() && this.identity.has('pricing.view'));
  protected readonly defaultView = toSignal(
    this.route.queryParamMap.pipe(map((params) => params.get('view') === 'default')), { initialValue: false },
  );
  private readonly directoryVersion = signal(0);
  private readonly ratesVersion = signal(0);
  protected readonly customers = toSignal(toObservable(this.directoryVersion).pipe(
    switchMap(() => this.rateCardHome && !this.canSwitchRateCard()
      ? of([]) : allPages((query) => this.pricing.customerOptions(query)).pipe(
        startWith(null), catchError(() => of(false as const)),
      )),
  ), { initialValue: null });
  protected readonly customerId = signal('');
  protected readonly customerOptions = computed(() => (this.customers() || []).map(({ id, name, contact }) => ({
    id,
    label: [name, contact].filter(Boolean).join(' · '),
  })));
  protected readonly customer = computed(() => (this.customers() || []).find((customer) => customer.id === this.customerId()));
  private readonly selection = computed(() => ({ id: this.customerId(), version: this.ratesVersion() }));
  private readonly rateResult = toSignal(toObservable(this.selection).pipe(
    switchMap(({ id }) => id ? this.pricing.customerRates(id).pipe(
      map((card) => ({ id, card, failed: false })),
      startWith({ id, card: null, failed: false }),
      catchError(() => of({ id, card: null, failed: true })),
    ) : of(null)),
  ), { initialValue: null });
  protected readonly activeCardId = signal('');
  protected readonly creatingCard = signal(false);
  protected readonly customerCard = computed(() => {
    const result = this.rateResult();
    return result?.id === this.customerId() ? result : null;
  });
  protected readonly namedCard = computed(() => this.customerCard()?.card?.named_cards?.find(card => card.id === this.activeCardId()));
  protected readonly rateCard = computed(() => {
    const result = this.customerCard();
    const named = this.namedCard();
    if (!result?.card || !named) return result;
    return { ...result, card: { currency: result.card.currency, rates: named.rates,
      fuel_preference: result.card.fuel_preference, fuel_preview: named.fuel_preview } };
  });
  protected readonly canCopyDefaultBands = computed(() => !!this.namedCard()
    && !this.namedCard()?.rates.some(rate => rate.zoned)
    && this.customerCard()?.card?.rates.some(rate => rate.band_pricing));

  protected copyDefaultBands(): void {
    const card = this.namedCard();
    if (!card || !this.canManage() || !this.canCopyDefaultBands() || this.saving()) return;
    this.write(this.pricing.copyDefaultCdiBands(this.customerId(), card.id), ({ added }) =>
      `Copied ${added} rates to ${card.name}. You can edit them under Band details.`);
  }

  protected chooseCard(id: string): void {
    this.activeCardId.set(id);
    this.showBandDetails.set(false);
    this.creatingCard.set(false);
    this.editor.set(null);
    this.actionError.set(null);
    this.message.set(null);
    this.showingDrafts.set(false);
    this.selectedGroupId.set(null);
  }

  protected createCard(name: string): void {
    const trimmed = name.trim();
    if (!trimmed || !this.canManage() || this.saving() || !this.customerCard()?.card?.named_cards) return;
    this.write(this.pricing.createCustomerRateCard(this.customerId(), trimmed), card => {
      this.chooseCard(card.id);
      return 'Rate card created.';
    });
  }

  protected readonly savedFuelPreference = signal<CustomerFuelPreferenceResult | null>(null);
  protected readonly fuelPreference = computed(() => this.savedFuelPreference() ?? this.rateCard()?.card?.fuel_preference);
  protected readonly fuelPreview = computed(() => {
    const saved = this.savedFuelPreference();
    return saved ? saved.fuel_preview : this.rateCard()?.card?.fuel_preview;
  });
  protected readonly hasFuelRates = computed(() =>
    this.rateCard()?.card?.rates.some((rate) => rate.zoned || rate.route_fuel) ?? false);
  protected readonly bandName = computed(() => {
    const name = this.customer()?.name ?? '';
    return name.includes('(CDI)') ? 'CDI' : name;
  });
  protected readonly hasCdiBands = computed(() => {
    const card = this.rateCard()?.card;
    return !!card && (card.uses_company_zones || card.rates.some((rate) => rate.band_pricing));
  });
  protected readonly hasCompanyCrewRates = computed(() =>
    this.rateCard()?.card?.rates.some((rate) => rate.crew_rates && !rate.route_fuel && !rate.transferred_band && !rate.copied_band) ?? false);
  protected readonly canCopyBands = computed(() =>
    this.canManage() && (this.rateCard()?.card?.rates.some((rate) => rate.zoned && !rate.copied_band && !rate.transferred_band) ?? false));
  protected readonly showingDrafts = signal(false);
  protected readonly canDownloadCard = computed(() => (this.hasCdiBands() || !!this.namedCard()?.rates.length) && !this.showingDrafts()
    && (this.canManage() || this.identity.has('pricing.view')));
  protected readonly downloadingCard = signal(false);
  protected readonly cardDownloadError = signal<string | null>(null);
  protected readonly selectedGroupId = signal<string | null>(null);
  protected readonly showBandDetails = signal(false);
  protected readonly rateGroups = computed(() => {
    const groups = new Map<string, RateGroup>();
    const card = this.rateCard()?.card;
    const visibleRates = this.showingDrafts() ? card?.draft_rates : card?.rates;
    for (const rate of visibleRates ?? []) {
      const zone = rate.zone;
      const route = !zone && !rate.zoned && rate.route_fuel
        ? /^(.+)\s+·\s+(AUV|\d+-wheeler)$/i.exec(rate.label.trim()) : null;
      const destination = route?.[1].trim();
      const id = destination ? `destination:${destination.toLowerCase()}` : zone ? `zone:${zone.code}`
        : rate.zoned ? UNGROUPED_RATES : rate.route_fuel ? ROUTE_RATES : FIXED_RATES;
      let group = groups.get(id);
      if (!group) {
        group = {
          id,
          label: rate.band_pricing && zone ? zone.code
            : destination || zone?.name || zone?.code || (rate.zoned ? 'Other zoned rates' : rate.route_fuel ? 'Route rates' : 'Fixed rates'),
          bandName: rate.band_pricing && zone?.name !== zone?.code ? zone?.name : undefined,
          range: zone?.band,
          minKm: zone?.min_km ?? Number.POSITIVE_INFINITY,
          destination: Boolean(destination),
          rows: [],
        };
        groups.set(id, group);
      }
      group.rows.push({ rate, label: destination && route ? route[2] : rate.label });
    }
    for (const group of groups.values()) {
      if (group.destination) {
        group.rows.sort((a, b) => (parseInt(a.label, 10) || 0) - (parseInt(b.label, 10) || 0));
      }
    }
    return [...groups.values()].sort((a, b) => a.minKm - b.minKm || rateGroupOrder.compare(a.id, b.id));
  });
  protected readonly showRateGroups = computed(() =>
    this.rateGroups().length > 1 || this.rateGroups().some(({ id }) => id !== FIXED_RATES && id !== ROUTE_RATES));
  protected readonly cdiBandRates = computed(() => this.showingDrafts() || !this.hasCdiBands() ? []
    : this.rateGroups().flatMap((group) => group.rows.map(({ rate }) => rate).filter((rate) => rate.band_pricing)));
  protected readonly existingBands = computed(() => this.rateGroups()
    .flatMap(group => group.rows[0]?.rate.band_pricing && group.rows[0].rate.zone ? [group.rows[0].rate.zone] : []));
  protected readonly canQuoteCdi = computed(() => this.identity.has('pricing.view') || this.identity.can('trips.manage'));
  protected readonly activeGroup = computed(() =>
    this.rateGroups().find(({ id }) => id === this.selectedGroupId()) ?? this.rateGroups().at(0));
  protected readonly rateGroupPickerLabel = computed(() => {
    if (this.hasCdiBands()) return 'Company bands';
    const groups = this.rateGroups();
    if (!groups.some((group) => group.destination)) return 'Distance bands';
    return groups.some((group) => group.rows[0]?.rate.zoned) ? 'Rate groups' : 'Destinations';
  });

  protected readonly editor = signal<{ rateId?: string; usesBaseAmount?: boolean; editCrew?: 'route' | 'band'; editBand?: boolean } | null>(null);
  protected readonly truckOptions = signal<{ categories: TruckCategory[]; sizes: TruckSize[] } | null>(null);
  protected readonly saving = signal(false);
  protected readonly message = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly inputClass = 'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none';

  protected readonly form = inject(FormBuilder).nonNullable.group({
    code: ['', [Validators.maxLength(20), Validators.pattern(/^[a-zA-Z0-9_-]+$/)]],
    minKm: [null as number | null, [Validators.min(0), Validators.max(100000), Validators.pattern(/^\d+$/)]],
    maxKm: [null as number | null, [Validators.min(0), Validators.max(100000), Validators.pattern(/^\d+$/)]],
    category: [''],
    size: [''],
    label: ['', [Validators.required, Validators.maxLength(160)]],
    amount: [null as number | null, [Validators.required, Validators.min(0), Validators.max(1_000_000), Validators.pattern(/^\d+(\.\d{1,2})?$/)]],
    notes: ['', Validators.maxLength(1000)],
    driver: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    helper: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    allowance: [null as number | null, [Validators.min(0), Validators.max(2_000_000)]],
    perKm: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    perKg: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    minimum: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    dieselStep: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    dieselBaseline: [null as number | null, [Validators.min(0.01), Validators.max(1000)]],
  });

  protected saveDemurrageFee(amount: string): void {
    if (!this.canManage() || this.saving() || this.rateCard()?.card?.demurrage_hourly_cents === undefined) return;
    const value = amount === '' ? null : Math.round(Number(amount) * 100);
    this.write(this.pricing.saveDemurrageFee(this.customerId(), value), 'Demurrage fee saved.');
  }

  protected reloadCustomers(): void {
    this.directoryVersion.update((version) => version + 1);
  }

  protected reloadRates(): void {
    this.savedFuelPreference.set(null);
    this.ratesVersion.update((version) => version + 1);
  }

  protected chooseCustomer(id: string): void {
    if (id === this.customerId() || this.saving()) return;
    this.savedFuelPreference.set(null);
    this.chooseCard('');
    this.customerId.set(id);
    this.showingDrafts.set(false);
    this.showBandDetails.set(false);
    this.selectedGroupId.set(null);
    this.editor.set(null);
    this.actionError.set(null);
    this.cardDownloadError.set(null);
    this.message.set(null);
  }

  protected fillBandRange(code: string): void {
    const band = this.existingBands().find(zone => zone.code.toUpperCase() === code.trim().toUpperCase());
    if (band) this.form.patchValue({ minKm: band.min_km, maxKm: band.max_km ?? null });
  }

  protected addBand(): void {
    if (!this.canManage() || !this.customerCard()?.card?.named_cards || this.saving()) return;
    const example = this.cdiBandRates()[0] ?? this.customerCard()?.card?.rates.find(rate => rate.band_pricing);
    const baseline = example?.band_pricing?.diesel_baseline_cents;
    this.form.reset({ minKm: 0, perKm: 0, perKg: 0, minimum: 0, dieselStep: 0,
      dieselBaseline: baseline ? baseline / 100 : null });
    this.message.set(null);
    this.actionError.set(null);
    this.editor.set({ usesBaseAmount: true, editBand: true, editCrew: 'band' });
    if (!this.truckOptions()) {
      forkJoin([this.rateCards.truckCategories(true), this.rateCards.truckSizes(true)])
        .pipe(takeUntilDestroyed(this.destroy)).subscribe({
          next: ([categories, sizes]) => this.truckOptions.set({ categories: categories.data, sizes: sizes.data }),
          error: () => this.actionError.set('Could not load truck options. Cancel and reopen Add band to retry.'),
        });
    }
  }

  protected editRate(rate?: CustomerRate): void {
    const crew = rate?.crew_rates;
    const band = rate?.band_pricing;
    this.form.reset({
      label: rate?.label ?? '', amount: rate ? rate.amount_cents / 100 : null, notes: rate?.notes ?? '',
      driver: crew?.driver_salary_cents == null ? null : crew.driver_salary_cents / 100,
      helper: crew?.helper_salary_cents == null ? null : crew.helper_salary_cents / 100,
      allowance: crew?.allowance_cents == null ? null : crew.allowance_cents / 100,
      perKm: band ? band.per_km_cents / 100 : null,
      perKg: band ? band.per_kg_cents / 100 : null,
      minimum: band ? band.minimum_cents / 100 : null,
      dieselStep: band ? band.diesel_step_cents / 100 : null,
      dieselBaseline: band ? band.diesel_baseline_cents / 100 : null,
    });
    this.message.set(null);
    this.actionError.set(null);
    this.editor.set({
      rateId: rate?.id,
      usesBaseAmount: !!(rate?.zoned || rate?.route_fuel),
      editCrew: rate?.transferred_band || rate?.copied_band ? 'band'
        : rate?.route_fuel && this.rateCard()?.card?.can_edit_route_crew ? 'route' : undefined,
      editBand: !!band,
    });
  }

  protected cancelEdit(): void {
    this.editor.set(null);
    this.actionError.set(null);
  }

  protected save(): void {
    const editing = this.editor();
    const id = this.customerId();
    if (!editing || !id || !this.canManage() || this.form.invalid || this.saving()) return;
    const { label, amount, notes, driver, helper, allowance, perKm, perKg, minimum, dieselStep, dieselBaseline,
      code, minKm, maxKm, category, size } = this.form.getRawValue();
    const addingBand = editing.editBand && !editing.rateId;
    if (addingBand && (!code || minKm === null || (maxKm !== null && maxKm < minKm))) {
      this.actionError.set('Enter a band code and a starting distance. The end must be at least the start.');
      return;
    }
    if (!label.trim() || amount === null) {
      this.actionError.set('Enter a rate name and amount.');
      return;
    }
    if (editing.editBand && (perKm === null || perKg === null || minimum === null || dieselStep === null || dieselBaseline === null)) {
      this.actionError.set('Enter all band prices. Use zero for charges that do not apply.');
      return;
    }

    this.write(this.pricing.saveCustomerRate(id, {
      ...(addingBand && minKm !== null ? { band: {
        code: code.toUpperCase(), min_km: minKm, max_km: maxKm,
        truck_category_id: category || null, truck_size_id: size || null,
      } } : {}),
      ...(!editing.rateId && this.activeCardId() ? { rate_card_id: this.activeCardId() } : {}),
      label: label.trim(), amount_cents: Math.round(amount * 100), notes: notes.trim() || null,
      ...(editing.editCrew ? { crew_rates: {
        driver_salary_cents: driver === null ? null : Math.round(driver * 100),
        helper_salary_cents: helper === null ? null : Math.round(helper * 100),
        allowance_cents: allowance === null ? null : Math.round(allowance * 100),
      } } : {}),
      ...(editing.editBand ? { band_pricing: {
        per_km_cents: Math.round((perKm ?? 0) * 100),
        per_kg_cents: Math.round((perKg ?? 0) * 100),
        minimum_cents: Math.round((minimum ?? 0) * 100),
        diesel_step_cents: Math.round((dieselStep ?? 0) * 100),
        diesel_baseline_cents: Math.round((dieselBaseline ?? 0) * 100),
      } } : {}),
    }, editing.rateId), () => {
      if (!editing.rateId && (addingBand || this.hasCdiBands())) this.showBandDetails.set(true);
      return addingBand ? 'Band rate saved.' : 'Rate saved.';
    }, editing.rateId ? undefined : addingBand ? `zone:${code.toUpperCase()}` : FIXED_RATES);
  }

  protected chooseRateView(drafts: boolean): void {
    if (this.saving() || this.showingDrafts() === drafts) return;
    this.showingDrafts.set(drafts);
    this.selectedGroupId.set(null);
    this.cancelEdit();
  }

  protected copyBands(): void {
    const id = this.customerId();
    if (!id || !this.canCopyBands() || this.saving()) return;
    this.write(this.pricing.copyCustomerBands(id), ({ added, customers }) =>
      added ? `Added ${added} draft rates across ${customers} customer cards.` : 'All customer cards already have a copy of these bands.');
  }

  protected initializeCdiCard(): void {
    const id = this.customerId();
    if (!id || !this.rateCard()?.card?.uses_company_zones || !this.canManage() || this.saving()) return;
    this.write(this.pricing.initializeCdiCard(id), ({ added }) => `Copied ${added} rates to CDI’s separate card.`);
  }

  protected downloadCdiRateCard(): void {
    const customerId = this.customerId();
    if (!customerId || !this.canDownloadCard() || this.saving() || this.downloadingCard()) return;

    this.downloadingCard.set(true);
    this.cardDownloadError.set(null);
    const card = this.namedCard();
    const slug = [this.bandName(), card?.name].filter(Boolean).join('-').toLowerCase().replace(/[^a-z0-9-]/g, '');
    const download = card ? this.pricing.downloadCdiRateCard(customerId, card.id) : this.pricing.downloadCdiRateCard(customerId);
    download.pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.downloadingCard.set(false)),
    ).subscribe({
      next: (file) => saveDownload(file, `cargorush-${slug}-trucking-rate-card.pdf`),
      error: () => {
        if (this.customerId() === customerId) this.cardDownloadError.set('Could not download the rate card. Try again.');
      },
    });
  }

  protected async publishDraft(rate: CustomerRate): Promise<void> {
    const customer = this.customer();
    if (!customer || !rate.is_draft || !this.canManage() || this.saving()) return;
    const confirmed = await this.confirm.ask({
      title: 'Publish rate?',
      body: `Make “${rate.label}” available in New Trip for ${customer.name}?`,
      confirmLabel: 'Publish rate',
    });
    if (confirmed && !this.destroy.destroyed && !this.saving() && this.customerId() === customer.id) {
      this.write(this.pricing.publishCustomerDraft(customer.id, rate.id), 'Rate published.');
    }
  }

  protected async remove(rate: CustomerRate): Promise<void> {
    const customer = this.customer();
    if (!customer || !this.canManage() || this.saving()) return;
    const confirmed = await this.confirm.ask({
      title: 'Remove customer rate?', body: `Remove “${rate.label}” from ${customer.name}’s rate card?`,
      confirmLabel: 'Remove rate', danger: true,
    });
    if (confirmed && !this.destroy.destroyed && !this.saving() && this.customerId() === customer.id) {
      this.write(this.pricing.removeCustomerRate(customer.id, rate.id), 'Rate removed.');
    }
  }

  protected chooseRateGroup(id: string): void {
    if (this.saving()) return;
    this.selectedGroupId.set(id);
    this.cancelEdit();
  }

  protected formatFuelDifference(cents: number, currency: string): string {
    if (cents === 0) return `${fmt.pesos(0, currency)} fuel`;
    return `${cents > 0 ? '+' : '−'}${fmt.pesos(Math.abs(cents), currency)} fuel`;
  }

  private write<T>(request: Observable<T>, message: string | ((result: T) => string), selectedGroupId?: string): void {
    this.saving.set(true);
    this.actionError.set(null);
    this.message.set(null);
    request.pipe(takeUntilDestroyed(this.destroy), finalize(() => this.saving.set(false))).subscribe({
      next: (result) => {
        if (selectedGroupId) this.selectedGroupId.set(selectedGroupId);
        this.editor.set(null);
        this.message.set(typeof message === 'string' ? message : message(result));
        this.reloadRates();
      },
      error: (error: HttpErrorResponse) => this.actionError.set(error.error?.message ?? 'Could not update the rate. Try again.'),
    });
  }
}
