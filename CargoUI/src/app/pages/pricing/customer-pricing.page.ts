import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { catchError, finalize, map, Observable, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CustomerFuelPreferenceResult, CustomerRate } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService } from '../../services/pricing/pricing.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { Confirm } from '../../shared/confirm';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { SearchPicker } from '../../shared/search-picker';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { CustomerFuelPreferencePanel } from './customer-fuel-preference';
import { DefaultPricing } from './default-pricing';
import { PricingPage } from './pricing.page';
import { QuotationsWorkspace } from './quotations-workspace';

interface RateGroup {
  id: string;
  label: string;
  range?: string;
  minKm: number;
  destination: boolean;
  rows: { rate: CustomerRate; label: string }[];
}

const FIXED_RATES = 'fixed';
const ROUTE_RATES = 'route';
const UNGROUPED_RATES = 'ungrouped';
const CDI_CDO_CUSTOMER_NAME = 'convenience distribution inc. (cdi) - cdo';
const rateGroupOrder = new Intl.Collator(undefined, { numeric: true });

@Component({
  selector: 'app-customer-pricing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MoneyInput,
    Card, CustomerFuelPreferencePanel, DefaultPricing, ErrorState, Field, PricingPage, QuotationsWorkspace,
    ReactiveFormsModule, RouterLink, SearchPicker, SkeletonRows,
  ],
  templateUrl: './customer-pricing.page.html',
})
export class CustomerPricingPage {
  private readonly pricing = inject(PricingService);
  private readonly identity = inject(IdentityService);
  private readonly confirm = inject(Confirm);
  private readonly destroy = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);

  protected readonly fmt = fmt;
  protected readonly canManage = computed(() => this.identity.can('pricing.manage'));
  protected readonly customerPricingEnabled = computed(() => this.identity.customerPricingEnabled?.() === true);
  protected readonly defaultView = toSignal(
    this.route.queryParamMap.pipe(map((params) => params.get('view') === 'default')), { initialValue: false },
  );
  private readonly directoryVersion = signal(0);
  private readonly ratesVersion = signal(0);
  protected readonly customers = toSignal(toObservable(this.directoryVersion).pipe(
    switchMap(() => allPages((query) => this.pricing.customerOptions(query)).pipe(
      startWith(null), catchError(() => of(false as const)),
    )),
  ), { initialValue: null });
  protected readonly customerId = signal('');
  protected readonly customerOptions = computed(() => (this.customers() || []).map(({ id, name, contact }) => ({
    id,
    label: [name, contact].filter(Boolean).join(' · '),
  })));
  protected readonly customer = computed(() => (this.customers() || []).find((customer) => customer.id === this.customerId()));
  protected readonly showCdiRateCard = computed(() =>
    this.customer()?.name.trim().toLowerCase() === CDI_CDO_CUSTOMER_NAME,
  );

  private readonly selection = computed(() => ({
    id: this.showCdiRateCard() ? null : this.customerId(),
    version: this.ratesVersion(),
  }));
  private readonly rateResult = toSignal(toObservable(this.selection).pipe(
    switchMap(({ id }) => id ? this.pricing.customerRates(id).pipe(
      map((card) => ({ id, card, failed: false })),
      startWith({ id, card: null, failed: false }),
      catchError(() => of({ id, card: null, failed: true })),
    ) : of(null)),
  ), { initialValue: null });
  protected readonly rateCard = computed(() => {
    const result = this.rateResult();
    return result?.id === this.customerId() ? result : null;
  });
  protected readonly savedFuelPreference = signal<CustomerFuelPreferenceResult | null>(null);
  protected readonly fuelPreference = computed(() => this.savedFuelPreference() ?? this.rateCard()?.card?.fuel_preference);
  protected readonly fuelPreview = computed(() => {
    const saved = this.savedFuelPreference();
    return saved ? saved.fuel_preview : this.rateCard()?.card?.fuel_preview;
  });
  protected readonly hasFuelRates = computed(() =>
    this.rateCard()?.card?.rates.some((rate) => rate.zoned || rate.route_fuel) ?? false);
  protected readonly hasCompanyCrewRates = computed(() =>
    this.rateCard()?.card?.rates.some((rate) => rate.crew_rates && !rate.transferred_band && !rate.copied_band) ?? false);
  protected readonly canCopyBands = computed(() =>
    this.canManage() && (this.rateCard()?.card?.rates.some((rate) => rate.zoned && !rate.copied_band && !rate.transferred_band) ?? false));
  protected readonly showingDrafts = signal(false);
  protected readonly selectedGroupId = signal<string | null>(null);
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
          label: destination || zone?.name || zone?.code || (rate.zoned ? 'Other zoned rates' : rate.route_fuel ? 'Route rates' : 'Fixed rates'),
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
  protected readonly activeGroup = computed(() =>
    this.rateGroups().find(({ id }) => id === this.selectedGroupId()) ?? this.rateGroups().at(0));
  protected readonly rateGroupPickerLabel = computed(() => {
    const groups = this.rateGroups();
    if (!groups.some((group) => group.destination)) return 'Distance bands';
    return groups.some((group) => group.rows[0]?.rate.zoned) ? 'Rate groups' : 'Destinations';
  });

  protected readonly editor = signal<{ rateId?: string; usesBaseAmount?: boolean; editCrew?: boolean } | null>(null);
  protected readonly saving = signal(false);
  protected readonly message = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly inputClass = 'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none';

  protected readonly form = inject(FormBuilder).nonNullable.group({
    label: ['', [Validators.required, Validators.maxLength(160)]],
    amount: [null as number | null, [Validators.required, Validators.min(0), Validators.max(1_000_000), Validators.pattern(/^\d+(\.\d{1,2})?$/)]],
    notes: ['', Validators.maxLength(1000)],
    driver: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    helper: [null as number | null, [Validators.min(0), Validators.max(1_000_000)]],
    allowance: [null as number | null, [Validators.min(0), Validators.max(2_000_000)]],
  });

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
    this.customerId.set(id);
    this.showingDrafts.set(false);
    this.selectedGroupId.set(null);
    this.editor.set(null);
    this.actionError.set(null);
    this.message.set(null);
  }

  protected editRate(rate?: CustomerRate): void {
    const crew = rate?.crew_rates;
    this.form.reset({
      label: rate?.label ?? '', amount: rate ? rate.amount_cents / 100 : null, notes: rate?.notes ?? '',
      driver: crew?.driver_salary_cents == null ? null : crew.driver_salary_cents / 100,
      helper: crew?.helper_salary_cents == null ? null : crew.helper_salary_cents / 100,
      allowance: crew?.allowance_cents == null ? null : crew.allowance_cents / 100,
    });
    this.message.set(null);
    this.actionError.set(null);
    this.editor.set({
      rateId: rate?.id,
      usesBaseAmount: !!(rate?.zoned || rate?.route_fuel),
      editCrew: rate?.transferred_band || rate?.copied_band,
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
    const { label, amount, notes, driver, helper, allowance } = this.form.getRawValue();
    if (!label.trim() || amount === null) {
      this.actionError.set('Enter a rate name and amount.');
      return;
    }

    this.write(this.pricing.saveCustomerRate(id, {
      label: label.trim(), amount_cents: Math.round(amount * 100), notes: notes.trim() || null,
      ...(editing.editCrew ? { crew_rates: {
        driver_salary_cents: driver === null ? null : Math.round(driver * 100),
        helper_salary_cents: helper === null ? null : Math.round(helper * 100),
        allowance_cents: allowance === null ? null : Math.round(allowance * 100),
      } } : {}),
    }, editing.rateId), 'Rate saved.', editing.rateId ? undefined : FIXED_RATES);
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
