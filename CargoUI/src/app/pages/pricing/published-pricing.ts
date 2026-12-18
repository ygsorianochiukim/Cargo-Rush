import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';

import { MoneyInput } from '../../shared/money-input';
import {
  blankQuote, calculateEstimate, canQuoteDelivery, canQuotePickup, canQuoteReturnDocs,
  Estimate, money, needsFuel, quoteDetails, resolutionRequirements,
} from '../../../../../shared/quotations/estimate';
import { fuelTier, Lane, MODES, SERVICES, TERMS } from '../../../../../shared/quotations/rates';
import { IdentityService } from '../../services/identity/identity.service';
import { PublishedCatalog, PublishedPricingService, QuotationResolution } from '../../services/pricing/published-pricing.service';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { PublishedQuoteSheet } from './published-quote-sheet';

@Component({
  selector: 'app-published-pricing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, DataTable, Field, PublishedQuoteSheet, ReactiveFormsModule],
  templateUrl: './published-pricing.html',
})
export class PublishedPricing {
  readonly catalog = input.required<PublishedCatalog>();
  readonly ratesOnly = input(false);

  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(PublishedPricingService);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private requestKey: string | null = null;
  protected readonly modes = MODES;
  protected readonly services = SERVICES;
  protected readonly form = inject(FormBuilder).nonNullable.group({
    ...blankQuote, serviceId: SERVICES[0].id, laneId: '',
  });
  private readonly values = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });
  protected readonly service = computed(() => SERVICES.find(({ id }) => id === this.values().serviceId) ?? SERVICES[0]);
  protected readonly lanes = computed(() => [...(this.catalog().rates[this.service().id] ?? [])]);
  protected readonly direction = computed(() => this.values().direction ?? 'outbound');
  protected readonly fuel = computed(() => needsFuel(this.service(), this.direction()));
  protected readonly pickup = computed(() => canQuotePickup(this.service()));
  protected readonly delivery = computed(() => canQuoteDelivery(this.service(), this.direction()));
  protected readonly returnDocs = computed(() => canQuoteReturnDocs(this.service(), this.direction()));
  protected readonly terms = computed(() => TERMS[this.service().mode]);
  protected readonly estimate = signal<Estimate | null>(null);
  protected readonly issued = signal<QuotationResolution | null>(null);
  protected readonly issuing = signal(false);
  protected readonly resolutionError = signal('');
  protected readonly canIssue = computed(() => this.identity.can('pricing.manage'));
  protected readonly error = signal('');
  protected readonly inputClass = 'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm text-cr-ink focus:border-cr-blue focus:outline-none';
  protected readonly columns = computed<Column<Lane>[]>(() => {
    const basis = this.service().basis;
    const columns: Column<Lane>[] = [
      { label: 'Location', kind: 'strong', value: (lane) => lane.place, sub: (lane) => lane.area },
      { label: ({ weight: 'First 5 kg', volume: '0.5 m³ minimum', 'roro-weight': '250 kg minimum', trip: 'Per trip' })[basis],
        kind: 'num', value: (lane) => money.format(lane.minimum) },
    ];
    if (basis !== 'trip') {
      columns.push({
        label: ({ weight: 'Excess per kg', volume: 'Per m³', 'roro-weight': 'Per kg' })[basis],
        kind: 'num', value: (lane) => money.format(lane.unitRate),
      });
    }
    if (this.service().id === 'general') {
      columns.push({ label: 'Excess per kg at 1 t+', kind: 'num', value: (lane) => money.format(lane.bulkRate ?? 0) });
    }
    return columns;
  });

  constructor() {
    this.form.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => {
      this.estimate.set(null);
      this.error.set('');
      this.issued.set(null);
      this.resolutionError.set('');
      this.requestKey = null;
    });
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((params) => {
      const service = SERVICES.find(({ id }) => id === params.get('service'));
      if (service) this.form.reset({ ...blankQuote, serviceId: service.id, laneId: params.get('lane') ?? '' });
    });
  }

  protected selectService(id: string): void {
    const service = SERVICES.find((option) => option.id === id);
    if (!service) return;
    this.form.reset({
      ...blankQuote,
      customer: this.form.controls.customer.value,
      ...quoteDetails(this.form.getRawValue()),
      direction: service.inbound ? this.direction() : 'outbound',
      serviceId: id,
      laneId: '',
    });
  }

  protected openLane(lane: Lane): void {
    void this.router.navigate(['/quotations'], {
      queryParams: { pricing: 'published', service: this.service().id, lane: lane.id },
    });
  }

  protected applyTier(diesel: number): void {
    const lane = this.selectedLane();
    const percent = lane && Number.isFinite(diesel) ? fuelTier(this.service(), lane, diesel) : null;
    if (percent === null) {
      this.error.set('Choose a route covered by Annex A and enter the current diesel price, or enter the verified percentage directly.');
      return;
    }
    this.form.patchValue({ fuelPercent: percent, fuelAnnexDiesel: diesel });
  }

  protected clearAnnex(clearRate = false): void {
    if (this.form.controls.fuelAnnexDiesel.value === null) return;
    this.form.patchValue(clearRate ? { fuelAnnexDiesel: null, fuelPercent: null } : { fuelAnnexDiesel: null });
  }

  protected calculate(): void {
    if (this.issuing() || this.issued()) return;
    const lane = this.selectedLane();
    this.error.set('');
    if (!lane) {
      this.error.set('Choose a published route.');
      return;
    }
    try {
      this.estimate.set(calculateEstimate(this.service(), lane, this.form.getRawValue()));
    } catch (error) {
      this.estimate.set(null);
      this.error.set(error instanceof Error ? error.message : 'Could not calculate the quotation.');
    }
  }

  protected recordResolution(): void {
    const estimate = this.estimate();
    if (!estimate || !this.canIssue() || this.issuing() || this.issued()) return;
    const missing = resolutionRequirements(estimate);
    if (missing.length) {
      this.resolutionError.set(`Add the required quotation details and recalculate: ${missing.join(', ')}.`);
      return;
    }

    this.resolutionError.set('');
    this.issuing.set(true);
    this.requestKey ??= crypto.randomUUID();
    this.api.recordResolution(estimate, this.requestKey).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (record) => {
        this.issuing.set(false);
        if (this.estimate() === estimate) this.issued.set(record);
      },
      error: () => {
        this.issuing.set(false);
        this.resolutionError.set('Could not record the resolution. Try again.');
      },
    });
  }

  protected print(): void {
    window.print();
  }

  private selectedLane(): Lane | undefined {
    return this.lanes().find(({ id }) => id === this.form.controls.laneId.value);
  }
}
