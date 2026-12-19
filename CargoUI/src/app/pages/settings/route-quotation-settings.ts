import { NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  afterNextRender, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject, Injector, output, signal,
  viewChild, viewChildren,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormArray, FormControl, FormGroup, FormRecord, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import {
  newRouteVehicles, pricesByDistance, pricesByWeight, RouteRateChange, routePricingSummary, routeRateDraft, RouteRateSettings, routeRateSettings,
} from '../../../../../shared/quotations/route-rate-settings';
import { RouteQuotationOptions, RouteQuotationService } from '../../services/pricing/route-quotation.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { MoneyInput } from '../../shared/money-input';
import { ErrorState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-route-quotation-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, Field, MoneyInput, NgTemplateOutlet, ReactiveFormsModule, RouterLink, SkeletonRows],
  template: `
    <app-card heading="Trucking quotation rates" icon="map-pin">
      @if (options(); as settings) {
        <p class="mb-3 text-sm text-cr-ink-muted">Choose how each vehicle type is priced.</p>
        @if (settings.used_by_portal) {
          <p class="mb-3 text-sm text-cr-ink-muted">Saved rates are also used on the public Quotations portal.</p>
        }
        <form [formGroup]="form" (ngSubmit)="save()" class="@container space-y-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-cr-ink">Vehicle types</h3>
            <button #addButton type="button" [disabled]="saving()" (click)="addVehicle()"
              class="rounded-control border border-cr-line px-3 py-2 text-sm font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50">Add vehicle type</button>
          </div>
          @for (vehicle of newVehicles.controls; track vehicle; let index = $index) {
            <fieldset [formGroup]="vehicle" class="min-w-0 rounded-control border border-cr-blue bg-cr-tint px-3 pt-2 pb-3">
              <legend class="px-1 text-sm font-semibold text-cr-blue">New vehicle type</legend>
              <div class="grid gap-3 @min-[32rem]:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <app-field label="Vehicle type name" class="min-w-0">
                  <input #vehicleName formControlName="name" maxlength="60" required
                    class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none" />
                </app-field>
                <app-field label="Capacity (CBM)" class="min-w-0">
                  <input type="number" formControlName="cbm" min="1" max="200" step="1" required
                    class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none" />
                </app-field>
              </div>
              <ng-container *ngTemplateOutlet="pricingFields; context: { $implicit: vehicle.controls.pricing }" />
              <button type="button" [disabled]="saving()" (click)="removeVehicle(index)"
                class="mt-1.5 min-h-8 text-xs font-semibold text-cr-blue hover:underline disabled:opacity-50">Remove new vehicle type</button>
            </fieldset>
          }
          @if (settings.truck_sizes.length) {
            <div class="rounded-control border border-cr-line px-3">
              <ul class="divide-y divide-cr-line">
                @for (size of settings.truck_sizes; track size.id) {
                  <li>
                    <details class="group">
                      <summary class="grid cursor-pointer list-none grid-cols-[minmax(0,1fr)_auto] items-center gap-3 py-3 group-open:border-b group-open:border-cr-line">
                        <span class="min-w-0 wrap-anywhere">
                          <strong class="block text-sm font-semibold">
                            {{ size.name }} @if (size.cbm) { <small class="font-normal text-cr-ink-muted">· {{ size.cbm }} CBM</small> }
                          </strong>
                          <span class="block text-sm text-cr-ink-muted">{{ pricingSummary(size) }}</span>
                        </span>
                        <span class="text-sm font-semibold text-cr-blue">Edit pricing</span>
                      </summary>
                      <ng-container *ngTemplateOutlet="pricingFields; context: { $implicit: rates.controls[size.id] }" />
                    </details>
                  </li>
                }
              </ul>
            </div>
          } @else if (!newVehicles.length) {
            <p class="rounded-control border border-dashed border-cr-line p-3 text-sm text-cr-ink-muted">Add a vehicle type to set its pricing.</p>
          }
          <div class="sticky bottom-0 z-10 space-y-2 border-t border-cr-line bg-cr-surface pt-3 pb-1">
            @if (error()) { <p role="alert" class="text-sm text-cr-red">{{ error() }}</p> }
            @if (saved()) { <p role="status" class="text-sm text-cr-success">Route quotation rates saved.</p> }
            <div class="flex flex-wrap items-center justify-between gap-3">
              <button type="submit" [disabled]="saving() || (rates.pristine && !newVehicles.length)"
                class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50">
                {{ saving() ? 'Saving…' : 'Save rates' }}
              </button>
              <a routerLink="/quotations" [queryParams]="{ pricing: 'per-km' }"
                class="text-sm font-semibold text-cr-blue hover:underline">Open route quote</a>
            </div>
          </div>
        </form>
      } @else if (error()) {
        <app-error-state [message]="error()" (retry)="load()" />
      } @else {
        <app-skeleton-rows [count]="2" />
      }
    </app-card>
    <ng-template #pricingFields let-pricing>
      <div class="grid gap-3 py-3" [formGroup]="pricing">
        <app-field label="Price by" class="w-full max-w-64">
          <select formControlName="mode" [class]="priceInput">
            <option value="distance">Distance (km)</option>
            <option value="weight">Cargo weight (kg)</option>
            <option value="combined">Cargo weight and distance</option>
            <option value="hidden">Hide from quotes</option>
          </select>
        </app-field>
        @let mode = pricing.controls.mode.value;
        @if (pricesByWeight(mode)) {
          <div class="grid items-end gap-3 @min-[32rem]:grid-cols-3">
            <app-field label="Included weight (kg)" class="min-w-0">
              <input type="number" formControlName="includedKg" min="0.001" max="100000" step="0.001" [class]="priceInput" />
            </app-field>
            <app-field label="Flat price for included weight (₱)" class="min-w-0">
              <input type="number" formControlName="weightBase" min="0" max="999999.99" step="0.01" [class]="priceInput" />
            </app-field>
            <app-field label="Price per extra kg (₱)" class="min-w-0">
              <input type="number" formControlName="excessKgRate" min="0" max="999999.99" step="0.01" [class]="priceInput" />
            </app-field>
          </div>
        }
        @if (pricesByDistance(mode)) {
          <div class="grid items-end gap-3 @min-[32rem]:grid-cols-3">
            <app-field label="Included distance (km)" class="min-w-0">
              <input type="number" formControlName="includedKm" min="0.001" max="40000" step="0.001" [placeholder]="mode === 'distance' ? 'Optional' : ''" [class]="priceInput" />
            </app-field>
            <app-field label="Flat price for included distance (₱)" class="min-w-0">
              <input type="number" formControlName="distanceBase" min="0" max="999999.99" step="0.01" [placeholder]="mode === 'distance' ? 'Optional' : ''" [class]="priceInput" />
            </app-field>
            <app-field [label]="mode === 'combined' || pricing.controls.includedKm.value != null ? 'Price per extra km (₱)' : 'Price per km (₱)'" class="min-w-0">
              <input moneyInput formControlName="rate" [min]="0.01" [max]="999999.99" [class]="priceInput" />
            </app-field>
          </div>
          @if (mode === 'distance') {
            <p class="text-sm text-cr-ink-muted">Leave the included distance and its price blank to charge per kilometer from the start.</p>
          }
        }
      </div>
    </ng-template>
  `,
})
export class RouteQuotationSettings {
  readonly ratesSaved = output<void>();

  private readonly api = inject(RouteQuotationService);
  private readonly destroy = inject(DestroyRef);
  private readonly injector = inject(Injector);
  private readonly addButton = viewChild<ElementRef<HTMLButtonElement>>('addButton');
  private readonly vehicleNames = viewChildren<ElementRef<HTMLInputElement>>('vehicleName');
  protected readonly options = signal<RouteQuotationOptions | null>(null);
  protected readonly rates = new FormRecord<ReturnType<typeof rateForm>>({});
  protected readonly newVehicles = new FormArray<FormGroup<{
    name: FormControl<string>; cbm: FormControl<number | null>; pricing: ReturnType<typeof rateForm>;
  }>>([]);
  protected readonly form = new FormGroup({ rates: this.rates, newVehicles: this.newVehicles });
  protected readonly saving = signal(false);
  protected readonly priceInput = 'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none';
  protected readonly saved = signal(false);
  protected readonly pricingSummary = routePricingSummary;
  protected readonly pricesByWeight = pricesByWeight;
  protected readonly pricesByDistance = pricesByDistance;
  protected readonly error = signal('');

  constructor() {
    this.load();
  }

  protected load(): void {
    this.error.set('');
    this.api.options().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (options) => this.applyOptions(options),
      error: () => this.error.set('Could not load route quotation rates.'),
    });
  }

  protected addVehicle(): void {
    this.saved.set(false);
    this.error.set('');
    this.newVehicles.push(new FormGroup({
      name: new FormControl('', { nonNullable: true }),
      cbm: new FormControl<number | null>(null),
      pricing: rateForm(),
    }));
    this.focusVehicle(this.newVehicles.length - 1);
  }

  protected removeVehicle(index: number): void {
    this.newVehicles.removeAt(index);
    this.error.set('');
    this.focusVehicle(Math.min(index, this.newVehicles.length - 1));
  }

  private focusVehicle(index: number): void {
    afterNextRender(() => {
      (this.vehicleNames()[index] ?? this.addButton())?.nativeElement.focus();
    }, { injector: this.injector });
  }

  protected save(): void {
    if (this.saving()) return;
    this.saved.set(false);
    this.error.set('');
    const vehicles = newRouteVehicles(this.newVehicles.getRawValue());
    if (typeof vehicles === 'string') {
      this.error.set(vehicles);
      return;
    }

    const rates: RouteRateChange[] = [];
    for (const [id, control] of Object.entries(this.rates.controls)) {
      if (!control.dirty) continue;
      const pricing = routeRateSettings(control.getRawValue());
      if (typeof pricing === 'string') {
        const size = this.options()?.truck_sizes.find((truck) => truck.id === id);
        this.error.set(size ? `${size.name}. ${pricing}` : pricing);
        return;
      }
      const { mode, rate, includedKm, distanceBase, includedKg, weightBase, excessKgRate } = control.controls;
      const distanceChanged = pricesByDistance(mode.value);
      const weightChanged = pricesByWeight(mode.value);
      rates.push({ id,
        ...(mode.dirty ? { quotation_pricing_mode: pricing.quotation_pricing_mode } : {}),
        ...(distanceChanged && rate.dirty ? { quotation_per_km_cents: pricing.quotation_per_km_cents } : {}),
        ...(distanceChanged && (includedKm.dirty || distanceBase.dirty) ? { quotation_distance_tier: pricing.quotation_distance_tier } : {}),
        ...(weightChanged && (includedKg.dirty || weightBase.dirty || excessKgRate.dirty) ? { quotation_weight_tier: pricing.quotation_weight_tier } : {}),
      });
    }
    if (!rates.length && !vehicles.length) return;
    if (this.form.invalid) {
      this.error.set('Enter valid pricing amounts and try again.');
      return;
    }

    this.saving.set(true);
    this.form.disable();
    this.api.saveRates(rates, vehicles).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (options) => {
        this.applyOptions(options);
        this.form.enable();
        this.saving.set(false);
        this.saved.set(true);
        this.ratesSaved.emit();
      },
      error: (response: HttpErrorResponse) => {
        this.form.enable();
        this.saving.set(false);
        this.error.set(response.status === 422
          ? response.error?.message ?? 'Check the rates and try again.'
          : 'Could not save route quotation settings. Try again.');
      },
    });
  }

  private applyOptions(options: RouteQuotationOptions): void {
    this.newVehicles.clear();
    for (const id of Object.keys(this.rates.controls)) this.rates.removeControl(id);
    for (const size of options.truck_sizes) {
      this.rates.addControl(size.id, rateForm(size));
    }
    this.form.markAsPristine();
    this.options.set(options);
  }
}

function rateForm(settings?: RouteRateSettings) {
  const draft = routeRateDraft(settings);
  return new FormGroup({
    mode: new FormControl(draft.mode, { nonNullable: true }),
    rate: new FormControl(draft.rate),
    includedKm: new FormControl(draft.includedKm),
    distanceBase: new FormControl(draft.distanceBase),
    includedKg: new FormControl(draft.includedKg),
    weightBase: new FormControl(draft.weightBase),
    excessKgRate: new FormControl(draft.excessKgRate),
  });
}
