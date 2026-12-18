import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormArray, FormBuilder, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import {
  BracketPayload,
  DieselState,
  PricingZone,
  TruckCategory,
  TruckSize,
} from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { CbmCard } from './cbm-card';
import { DistanceCard } from './distance-card';
import { Card } from '../../shared/card';
import { Confirm } from '../../shared/confirm';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { ListToolbar } from '../../shared/list-toolbar';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { StatusPill } from '../../shared/status-pill';

import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-pricing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    MoneyInput,
    TableView,
    Card,
    CbmCard,
    DistanceCard,
    Field,
    Icon,
    ListToolbar,
    ErrorState,
    RouterLink,
    SkeletonRows,
    StatusPill,
    ReactiveFormsModule,
  ],
  templateUrl: './pricing.page.html',
})
export class PricingPage {
  readonly showCustomerPricingLink = input(true);

  private readonly pricingApi = inject(PricingService);
  private readonly rateCard = inject(RateCardService);
  private readonly fb = inject(FormBuilder);
  private readonly confirm = inject(Confirm);
  private readonly identity = inject(IdentityService);

  protected readonly fmt = fmt;
  protected readonly canOpenCustomerPricing = computed(() =>
    this.showCustomerPricingLink() && this.identity.customerPricingEnabled() && this.identity.has('pricing.view'),
  );

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly zones = signal<PricingZone[] | null>(null);
  protected readonly loadError = signal<string | null>(null);
  protected readonly selectedId = signal<string | null>(null);
  protected readonly saving = signal(false);
  protected readonly saveError = signal<string | null>(null);

  protected readonly diesel = signal<DieselState | null>(null);
  protected readonly dieselSaving = signal(false);
  protected readonly dieselError = signal<string | null>(null);
  protected readonly categories = signal<TruckCategory[]>([]);
  protected readonly zoneClassFilter = signal('');
  protected readonly visibleZones = computed(() => {
    const zones = this.zones();
    const filter = this.zoneClassFilter();
    return filter ? zones?.filter((zone) => (zone.truck_category_id ?? 'shared') === filter) ?? null : zones;
  });
  protected readonly allSizes = signal<TruckSize[]>([]);
  protected readonly sizes = computed(() => this.allSizes().filter((size) => size.status === 'active'));


  protected readonly selected = computed(
    () => this.zones()?.find((zone) => zone.id === this.selectedId()) ?? null,
  );

  protected readonly creating = signal(false);

  protected readonly typed = signal<{ code: string; name: string; from: number; to: number | null; categoryId: string }>({
    code: '',
    name: '',
    from: 0,
    to: null,
    categoryId: '',
  });

  protected readonly duplicate = computed(() => {
    const { code, name } = this.typed();
    const mine = this.selectedId();
    const others = (this.zones() ?? []).filter((zone) => zone.id !== mine);

    const sameCode = others.find((zone) => zone.code.toUpperCase() === code.trim().toUpperCase());
    if (sameCode) {
      return { field: 'code' as const, zone: sameCode };
    }

    const sameName = others.find(
      (zone) => zone.name.trim().toLowerCase() === name.trim().toLowerCase(),
    );

    return sameName ? { field: 'name' as const, zone: sameName } : null;
  });

  protected readonly overlapping = computed(() => {
    const { from, to, categoryId } = this.typed();
    const mine = this.selectedId();
    const end = to === null ? Number.POSITIVE_INFINITY : to + 1;

    return (this.zones() ?? []).filter((zone) => {
      if (zone.id === mine || (zone.truck_category_id ?? '') !== categoryId) return false;

      const otherEnd = zone.max_km ?? Number.POSITIVE_INFINITY;

      return zone.min_km < end && from < otherEnd;
    });
  });

  protected readonly blocked = computed(() => {
    const { categoryId } = this.typed();
    const lines = this.rateLines().lines;
    const keys = lines.map((line) => `${categoryId || line.categoryId}|${line.sizeId}`);
    return this.duplicate() !== null || new Set(keys).size < keys.length
      || (!!categoryId && lines.some((line) => line.categoryId && line.categoryId !== categoryId));
  });

  protected blockedReason(): string {
    const clash = this.duplicate();

    if (clash !== null) {
      return clash.field === 'code'
        ? `Band ${clash.zone.code} already uses this code. Open that band and edit it rather than adding a second.`
        : `“${clash.zone.name}” is already a band. Open it and edit it rather than adding a second.`;
    }

    const { categoryId } = this.typed();
    if (categoryId && this.rateLines().lines.some((line) => line.categoryId && line.categoryId !== categoryId)) {
      return 'Move rates for other truck classes to their own zones first.';
    }

    return 'Two rate rows use the same truck class and size.';
  }

  protected readonly form: FormGroup = this.fb.group({
    name: ['', Validators.required],
    code: ['', Validators.required],
    truck_category_id: [''],
    min_km: [0, [Validators.required, Validators.min(0)]],
    max_km: [null as number | null],
    status: ['active'],
    diesel_baseline_cents: [null as number | null],
    notes: [''],
    brackets: this.fb.array([]),
  });

  protected readonly dieselForm = this.fb.group({
    price: [0, [Validators.required, Validators.min(0.01)]],
    source: [''],
  });

  constructor() {
    this.refresh();
    this.refreshDiesel();

    this.reloadCategories();

    this.form.valueChanges.subscribe(() => this.readForm());
  }

  private readForm(): void {
    const values = this.form.getRawValue() as Record<string, unknown>;
    const to = values['max_km'];

    this.typed.set({
      code: String(values['code'] ?? ''),
      name: String(values['name'] ?? ''),
      from: Number(values['min_km'] ?? 0),
      to: to === null || to === '' ? null : Number(to),
      categoryId: String(values['truck_category_id'] ?? ''),
    });

    const baseline = Math.round(Number(values['diesel_baseline_cents'] ?? 0) * 100);

    this.rateLines.set({
      baselineCents: baseline > 0 ? baseline : null,
      lines: this.brackets.controls.map((group) => ({
        categoryId: String(group.get('truck_category_id')?.value ?? ''),
        sizeId: String(group.get('truck_size_id')?.value ?? ''),
        label: String(group.get('label')?.value ?? ''),
        baseCents: Math.round(Number(group.get('base')?.value ?? 0) * 100),
        stepCents: Math.round(Number(group.get('diesel_step')?.value ?? 0) * 100),
      })),
    });
  }

  private readonly rateLines = signal<{
    baselineCents: number | null;
    lines: { categoryId: string; sizeId: string; label: string; baseCents: number; stepCents: number }[];
  }>({ baselineCents: null, lines: [] });

  private rateAtDiesel(
    line: { baseCents: number; stepCents: number }, price: number, baseline: number, state: DieselState | null,
  ): number {
    if (line.stepCents > 0) {
      const steps = Math.trunc((price - baseline) / 100);
      return Math.max(0, line.baseCents + line.stepCents * steps);
    }
    if (baseline <= 0 || state === null) return line.baseCents;

    const move = ((price - baseline) / baseline) * 10_000;
    const moveBp = Math.sign(move) * Math.round(Math.abs(move));
    const adjustment = moveBp * state.sensitivity;
    const cap = Math.abs(state.cap_bp);
    const bp = Math.max(-cap, Math.min(cap, Math.sign(adjustment) * Math.round(Math.abs(adjustment))));
    return Math.max(0, Math.round(line.baseCents * (10_000 + bp) / 10_000));
  }

  protected readonly dieselGrid = computed(() => {
    const { baselineCents, lines } = this.rateLines();
    const state = this.diesel();
    const baseline = baselineCents ?? state?.baseline_cents ?? 0;
    const today = state?.current?.price_per_litre_cents ?? null;
    const baselinePesos = Math.floor(baseline / 100);
    const todayPesos = Math.floor((today ?? baseline) / 100);
    const first = Math.min(todayPesos, Math.max(baselinePesos, todayPesos - 7));
    const nearby = Array.from({ length: 15 }, (_, offset) => (first + offset) * 100);
    const columns = today === null ? nearby : [today, ...nearby.filter((price) => price !== today)];
    const priced = (line: { baseCents: number; stepCents: number }) =>
      columns.map((price) => this.rateAtDiesel(line, price, baseline, state));

    const cardCbm = state?.card_cbm ?? 28;
    const fleet = lines.find((line) => line.categoryId === '' && line.sizeId === '');
    const scaled = fleet
      ? this.sizes()
          .filter((size) => size.cbm !== cardCbm && !lines.some((line) => line.sizeId === size.id && line.categoryId === ''))
          .map((size) => ({
            label: `${size.name} · ${size.cbm} cbm`,
            prices: priced(fleet).map((cents) => Math.round((cents * size.cbm) / cardCbm)),
          }))
      : [];

    return {
      today,
      columns,
      cardCbm,
      hasScaled: scaled.length > 0,
      rows: [
        ...lines.map((line) => {
          const size = this.allSizes().find((option) => option.id === line.sizeId);
          return { label: size ? `${line.label} · ${size.cbm} cbm` : line.label, prices: priced(line), scaled: false };
        }),
        ...scaled.map((row) => ({ ...row, scaled: true })),
      ],
    };
  });

  protected readonly fleetToday = computed(() => {
    const zone = this.selected();
    const { baselineCents, lines } = this.rateLines();
    const fleet = lines.find((line) => line.categoryId === '' && line.sizeId === '');
    const state = this.diesel();

    if (!zone || !fleet) return null;

    const baseline = baselineCents ?? state?.baseline_cents ?? 0;
    const today = state?.current?.price_per_litre_cents ?? baseline;

    return {
      code: zone.code,
      truck_category_id: zone.truck_category_id ?? '',
      cents: this.rateAtDiesel(fleet, today, baseline, state),
    };
  });

  protected reloadCategories(): void {
    this.rateCard.truckCategories().subscribe({
      next: (envelope) => this.categories.set(envelope.data),
      error: () => this.categories.set([]),
    });

    this.rateCard.truckSizes().subscribe({
      next: (envelope) => this.allSizes.set(envelope.data),
      error: () => this.allSizes.set([]),
    });
  }

  protected get brackets(): FormArray<FormGroup> {
    return this.form.get('brackets') as FormArray<FormGroup>;
  }

  protected refresh(): void {
    this.pricingApi.list().subscribe({
      next: (response) => {
        this.zones.set(response.data);
        this.loadError.set(null);

        if (this.selectedId() === null || !response.data.some((z) => z.id === this.selectedId())) {
          const first = response.data[0] ?? null;
          first ? this.select(first) : this.selectedId.set(null);
        }
      },
      error: () => {
        this.zones.set(null);
        this.loadError.set('Could not load the rate card. Check the connection and try again.');
      },
    });
  }

  private refreshDiesel(): void {
    this.pricingApi.diesel().subscribe({
      next: (state) => this.showDiesel(state),
      error: () => this.diesel.set(null),
    });
  }

  private showDiesel(state: DieselState): void {
    this.diesel.set(state);
    this.dieselForm.patchValue({ price: (state.current?.price_per_litre_cents ?? state.baseline_cents) / 100 });
  }


  protected select(zone: PricingZone): void {
    this.creating.set(false);
    this.selectedId.set(zone.id);
    this.saveError.set(null);

    this.form.reset({
      name: zone.name,
      code: zone.code,
      min_km: zone.min_km,
      max_km: zone.max_km === null ? null : zone.max_km - 1,
      status: zone.status,
      diesel_baseline_cents: zone.diesel_baseline_cents ? zone.diesel_baseline_cents / 100 : null,
      notes: zone.notes ?? '',
    });

    this.brackets.clear();
    zone.brackets.forEach((bracket) => this.brackets.push(this.bracketGroup(bracket)));
    this.readForm();
  }

  protected startNew(): void {
    this.creating.set(true);
    this.selectedId.set(null);
    this.saveError.set(null);

    const filter = this.zoneClassFilter();
    const categoryId = this.categories().some((category) => category.id === filter && category.status === 'active') ? filter : '';
    const last = this.zones()?.filter((zone) => (zone.truck_category_id ?? '') === categoryId)
      .reduce((furthest, zone) => Math.max(furthest, zone.max_km ?? 0), 0);

    this.form.reset({
      name: '',
      code: '',
      truck_category_id: categoryId,
      min_km: last ?? 0,
      max_km: null,
      status: 'active',
      diesel_baseline_cents: null,
      notes: '',
    });

    this.brackets.clear();
    this.brackets.push(this.bracketGroup({ label: 'Current fleet', base_cents: 0 }));
    this.readForm();
  }

  private bracketGroup(bracket: Partial<Omit<BracketPayload, 'min_km' | 'max_km'>>): FormGroup {
    return this.fb.group({
      id: [bracket.id ?? null],
      label: [bracket.label ?? '', Validators.required],
      truck_category_id: [bracket.truck_category_id ?? ''],
      truck_size_id: [bracket.truck_size_id ?? ''],
      base: [(bracket.base_cents ?? 0) / 100],
      diesel_step: [(bracket.diesel_step_cents ?? 0) / 100],
      driver_salary: [bracket.driver_salary_cents == null ? null : bracket.driver_salary_cents / 100, [Validators.min(0), Validators.max(1_000_000)]],
      helper_salary: [bracket.helper_salary_cents == null ? null : bracket.helper_salary_cents / 100, [Validators.min(0), Validators.max(1_000_000)]],
      allowance: [bracket.allowance_cents == null ? null : bracket.allowance_cents / 100, [Validators.min(0), Validators.max(2_000_000)]],
      per_km: [(bracket.per_km_cents ?? 0) / 100],
      per_kg: [(bracket.per_kg_cents ?? 0) / 100],
      minimum: [(bracket.minimum_cents ?? 0) / 100],
    });
  }

  protected addBracket(): void {
    const categoryId = this.typed().categoryId;
    const classes = categoryId ? [{ id: '', name: this.zoneClassName(categoryId) }]
      : [...this.categories().filter((category) => category.status === 'active'), { id: '', name: 'Current fleet' }];
    const next = [{ id: '', name: '' }, ...this.sizes()].flatMap((size) =>
      classes.map((category) => ({ category, size })),
    ).find(({ category, size }) => !this.rateTakenElsewhere(-1, category.id, size.id));
    const last = this.brackets.at(this.brackets.length - 1);

    this.brackets.push(
      this.bracketGroup({
        label: next?.category.name ?? 'Rate',
        truck_category_id: next?.category.id || null,
        truck_size_id: next?.size.id || null,
        diesel_step_cents: Math.round(Number(last?.get('diesel_step')?.value ?? 0) * 100),
      }),
    );

    this.readForm();
  }

  protected removeBracket(index: number): void {
    this.brackets.removeAt(index);
    this.brackets.markAsDirty();
    this.readForm();
  }

  protected rateTakenElsewhere(index: number, categoryId: string, sizeId: string): boolean {
    return this.brackets.controls.some(
      (group, at) => at !== index && group.value.truck_size_id === sizeId
        && (this.typed().categoryId || group.value.truck_category_id === categoryId),
    );
  }

  protected zoneClassName(id: string | null | undefined): string {
    return id ? this.categories().find((category) => category.id === id)?.name ?? 'Truck class' : 'Shared';
  }

  protected save(): void {
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }

    if (this.blocked()) {
      this.saveError.set(this.blockedReason());

      return;
    }

    this.saving.set(true);
    this.saveError.set(null);

    const values = this.form.getRawValue() as Record<string, unknown>;

    const to = values['max_km'];

    const payload = {
      name: String(values['name']),
      code: String(values['code']),
      truck_category_id: String(values['truck_category_id'] ?? '') || null,
      min_km: Number(values['min_km'] ?? 0),
      max_km: to === null || to === '' ? null : Number(to) + 1,
      status: values['status'] as PricingZone['status'],
      diesel_baseline_cents: values['diesel_baseline_cents']
        ? Math.round(Number(values['diesel_baseline_cents']) * 100)
        : null,
      notes: String(values['notes'] ?? '') || null,
      brackets: this.brackets.controls.map((group) => {
        const bracket = group.getRawValue() as Record<string, unknown>;

        return {
          id: (bracket['id'] as string | null) ?? null,
          label: String(bracket['label']),
          truck_category_id: (bracket['truck_category_id'] as string) || null,
          truck_size_id: (bracket['truck_size_id'] as string) || null,
          base_cents: Math.round(Number(bracket['base'] ?? 0) * 100),
          diesel_step_cents: Math.round(Number(bracket['diesel_step'] ?? 0) * 100),
          driver_salary_cents: bracket['driver_salary'] == null ? null : Math.round(Number(bracket['driver_salary']) * 100),
          helper_salary_cents: bracket['helper_salary'] == null ? null : Math.round(Number(bracket['helper_salary']) * 100),
          allowance_cents: bracket['allowance'] == null ? null : Math.round(Number(bracket['allowance']) * 100),
          per_km_cents: Math.round(Number(bracket['per_km'] ?? 0) * 100),
          per_kg_cents: Math.round(Number(bracket['per_kg'] ?? 0) * 100),
          minimum_cents: Math.round(Number(bracket['minimum'] ?? 0) * 100),
        };
      }),
    };

    const id = this.selectedId();
    const request =
      this.creating() || id === null
        ? this.pricingApi.create(payload)
        : this.pricingApi.update(id, payload);

    request.subscribe({
      next: (zone) => {
        this.saving.set(false);
        this.creating.set(false);
        this.selectedId.set(zone.id);
        this.refresh();
      },
      error: (error: HttpErrorResponse) => {
        this.saving.set(false);
        this.saveError.set(this.messageFor(error));
      },
    });
  }

  private messageFor(error: HttpErrorResponse): string {
    const errors = error.error?.errors as Record<string, string[]> | undefined;

    if (error.status === 422 && errors) {
      return Object.values(errors)[0]?.[0] ?? 'Check the figures on this card.';
    }

    return error.error?.message ?? 'Could not save this card. Check the connection and try again.';
  }

  protected async remove(zone: PricingZone): Promise<void> {
    const ok = await this.confirm.ask({
      title: `Delete ${zone.code} — ${zone.name}?`,
      body:
        `New runs of ${zone.band} will be saved unpriced unless another band covers them. ` +
        'Trips already priced keep their figure.',
      confirmLabel: 'Delete band',
      danger: true,
    });

    if (!ok) return;

    this.pricingApi.remove(zone.id).subscribe({
      next: () => {
        this.selectedId.set(null);
        this.refresh();
      },
      error: () => this.saveError.set('Could not delete this band.'),
    });
  }


  protected recordDiesel(): void {
    if (this.dieselSaving()) return;
    if (this.dieselForm.invalid) {
      this.dieselForm.markAllAsTouched();

      return;
    }

    const { price, source } = this.dieselForm.getRawValue();
    this.dieselSaving.set(true);
    this.dieselError.set(null);

    this.pricingApi
      .recordDiesel({
        price_per_litre_cents: Math.round(Number(price ?? 0) * 100),
        source: source || null,
      })
      .pipe(switchMap(() => this.pricingApi.diesel()), finalize(() => this.dieselSaving.set(false)))
      .subscribe({
        next: (state) => this.showDiesel(state),
        error: (response: HttpErrorResponse) => this.dieselError.set(response.error?.message ?? 'Could not confirm the diesel price. Try again.'),
      });
  }

  protected readonly adjustmentPct = computed(() => {
    const bp = this.diesel()?.adjustment_bp ?? 0;

    return `${bp >= 0 ? '+' : ''}${(bp / 100).toFixed(2)}%`;
  });

  protected readonly surcharging = computed(() => (this.diesel()?.adjustment_bp ?? 0) > 0);
  protected readonly discounting = computed(() => (this.diesel()?.adjustment_bp ?? 0) < 0);
}
