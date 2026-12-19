import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize } from 'rxjs';
import { FreightChargeSchedule } from './freight-charge-schedule';

import { CustomerRate, CustomerRateFuelPreview, QuoteBreakdown } from '../../models/pricing/pricing.model';
import { PricingService } from '../../services/pricing/pricing.service';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';

@Component({
  selector: 'app-cdi-rate-table',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DataTable, Field, FreightChargeSchedule, Modal, ReactiveFormsModule],
  template: `
    <app-data-table [columns]="columns()" [rows]="rates()" [minWidth]="840" [pageSize]="15"
      [rowAction]="canQuote() ? 'Quote' : null" [textRowAction]="true" [rowLabel]="rateLabel"
      searchPlaceholder="Search bands, distances or vehicles" (open)="openQuote($event)" />

    <app-modal title="Estimate a CDI trip" icon="tag" [open]="!!quotedRate()" [locked]="quoting()"
      [subtitle]="quotedRate()?.label" (closed)="quotedRate.set(null)">
      <form [formGroup]="form" (ngSubmit)="calculate()" class="space-y-3">
        <div class="grid gap-3 sm:grid-cols-3">
          <app-field label="Road distance (km)" required [hint]="quotedRate()?.zone?.band ?? ''">
            <input type="number" min="0.001" step="any" formControlName="distance" [class]="inputClass" [readOnly]="quoting()" />
          </app-field>
          <app-field label="Cargo weight (kg)">
            <input type="number" min="0" step="1" formControlName="weight" [class]="inputClass" [readOnly]="quoting()" />
          </app-field>
          <app-field label="Delivery drops" required>
            <input type="number" min="1" max="1000" step="1" formControlName="drops" [class]="inputClass" [readOnly]="quoting()" />
          </app-field>
        </div>
        @if (error(); as message) {
          <p class="text-sm text-cr-red" role="alert">{{ message }}</p>
        }
        <button type="submit" [disabled]="form.invalid || quoting()"
          class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface hover:bg-cr-blue-hover disabled:opacity-50">
          {{ quoting() ? 'Calculating…' : 'Calculate estimate' }}
        </button>
        @if (estimate(); as result) {
          <div class="space-y-1 rounded-control bg-cr-tint p-3 text-sm" role="status">
            <p class="font-semibold">Estimated trip total {{ fmt.pesos(result.total_cents ?? result.cents ?? 0, result.currency) }}</p>
            @if (result.drops?.charge_cents; as charge) {
              <p>Additional drops {{ fmt.pesos(charge, result.currency) }}</p>
            }
            @if (result.vat_cents; as vat) {
              <p>VAT included in total {{ fmt.pesos(vat, result.currency) }}</p>
            }
            <p class="text-cr-ink-muted">Pricing may change during the trip.</p>
          </div>
          <app-freight-charge-schedule mode="truck" [truckName]="quotedVehicle()" />
        }
      </form>
    </app-modal>
  `,
})
export class CdiRateTable {
  readonly customerId = input.required<string>();
  readonly currency = input.required<string>();
  readonly rates = input.required<CustomerRate[]>();
  readonly canQuote = input.required<boolean>();
  readonly fuelPreview = input<CustomerRateFuelPreview | null>();

  private readonly pricing = inject(PricingService);
  private readonly destroy = inject(DestroyRef);

  protected readonly fmt = fmt;
  protected readonly inputClass = 'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm text-cr-ink focus:border-cr-blue focus:outline-none';
  protected readonly quotedRate = signal<CustomerRate | null>(null);
  protected readonly quotedVehicle = computed(() => {
    const rate = this.quotedRate();
    return rate ? this.vehicleLabel(rate) : undefined;
  });
  protected readonly quoting = signal(false);
  protected readonly estimate = signal<QuoteBreakdown | null>(null);
  protected readonly error = signal<string | null>(null);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    distance: [null as number | null, [Validators.required, Validators.min(0.001)]],
    weight: [0 as number | null, [Validators.min(0), Validators.pattern(/^\d+$/)]],
    drops: [1, [Validators.required, Validators.min(1), Validators.max(1000), Validators.pattern(/^\d+$/)]],
  });

  protected readonly rateLabel = (rate: CustomerRate): string => rate.label;
  private readonly vehicleLabel = (rate: CustomerRate): string => {
    const prefix = `${rate.zone?.code} · ${rate.zone?.band} · `;
    return rate.label.startsWith(prefix) ? rate.label.slice(prefix.length) : rate.label;
  };
  protected readonly columns = computed<Column<CustomerRate>[]>(() => {
    const money = (cents: number) => fmt.pesos(cents, this.currency());
    const charge = (cents?: number) => cents ? money(cents) : null;
    const columns: Column<CustomerRate>[] = [
      { label: 'Band', kind: 'strong', value: (rate) => rate.zone?.code ?? null },
      { label: 'Distance', value: (rate) => rate.zone?.band ?? null },
      { label: 'Vehicle or rate', value: this.vehicleLabel },
      { label: 'Base fare', kind: 'num', value: (rate) => money(rate.amount_cents) },
    ];
    for (const [label, key] of [['Per km', 'per_km_cents'], ['Per kg', 'per_kg_cents'], ['Minimum', 'minimum_cents']] as const) {
      if (this.rates().some((rate) => rate.band_pricing?.[key])) {
        columns.push({ label, kind: 'num', value: (rate) => charge(rate.band_pricing?.[key]) });
      }
    }
    const fuel = this.fuelPreview();
    if (fuel?.price_per_litre_cents != null) {
      columns.push({ label: `Base at ${money(fuel.price_per_litre_cents)}/L diesel`, kind: 'num', value: (rate) => {
        const cents = fuel.adjusted_base_cents[rate.id];
        return cents == null ? null : money(cents);
      } });
    }
    return columns;
  });

  constructor() {
    this.form.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => {
      this.estimate.set(null);
      this.error.set(null);
    });
  }

  protected openQuote(rate: CustomerRate): void {
    if (!this.canQuote()) return;
    this.form.reset();
    this.quotedRate.set(rate);
  }

  protected calculate(): void {
    const rate = this.quotedRate();
    const { distance, weight, drops } = this.form.getRawValue();
    if (!rate || !this.canQuote() || this.form.invalid || distance === null || this.quoting()) return;

    this.quoting.set(true);
    this.error.set(null);
    this.estimate.set(null);
    this.pricing.quote({
      customer_id: this.customerId(),
      customer_rate_id: rate.id,
      distance_km: distance,
      weight_kg: weight ?? 0,
      drop_count: drops,
    }).pipe(takeUntilDestroyed(this.destroy), finalize(() => this.quoting.set(false))).subscribe({
      next: (result) => {
        if (result.cents === null) {
          this.error.set(result.reason ?? 'This rate does not cover the trip details.');
        } else {
          this.estimate.set(result);
        }
      },
      error: () => this.error.set('Could not calculate the trip estimate. Try again.'),
    });
  }
}
