import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';

import { TripAnalysis, TripAnalysisDraft, TripFuelSuggestion } from '../models/trip/trip.model';
import { TripService } from '../services/trip/trip.service';
import { fmt } from './format';

@Component({
  selector: 'app-trip-analyzer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <section class="rounded-control border border-cr-line p-3" aria-label="Trip projection">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-[13px] font-semibold">Trip projection</h3>
        <div class="flex flex-wrap gap-2">
          <button type="button" [class]="actionClass" [disabled]="!validInputs() || loading()" (click)="analyze(false)">
            Suggest fuel inputs
          </button>
          <button type="button" [class]="actionClass" [disabled]="!ready() || loading()" (click)="analyze(true)">
            Analyze trip with AI
          </button>
        </div>
      </div>
      <div class="mt-2 space-y-1 text-[13px]" aria-live="polite">
        @if (loading()) {
          <p class="text-cr-ink-muted">Calculating projection…</p>
        } @else if (result(); as result) {
          @if (result.distance_km !== null) {
            <p>Estimated trip distance <strong class="cr-num">{{ km(result.distance_km) }}</strong></p>
            <p class="text-cr-ink-muted">{{ sourceLabel(result) }}</p>
          } @else {
            <p class="text-cr-ink-muted">Enter the planned kilometers to estimate this route.</p>
          }
          @if (result.projected_end_odometer_km !== null) {
            <p>Projected ending odometer <strong class="cr-num">{{ km(result.projected_end_odometer_km) }}</strong></p>
          } @else if (result.distance_km !== null) {
            <p class="text-cr-ink-muted">Enter the current odometer to project the ending reading.</p>
          }
          @if (result.fuel_projection; as fuel) {
            @if (fuel.km_per_litre !== null) {
              <p>Fuel economy <strong class="cr-num">{{ fuel.km_per_litre }} km/L</strong>
                @if (fuelSource(fuel); as source) { <span class="text-cr-ink-muted"> · {{ source }}</span> }
              </p>
            } @else {
              <p class="text-cr-ink-muted">Enter expected km/L or choose a vehicle with recorded fuel use.</p>
            }
            @if (fuel.price_per_litre_cents !== null) {
              <p>Diesel price <strong class="cr-num">{{ pesos(fuel.price_per_litre_cents) }}/L</strong>
                @if (fuel.price_source === 'diesel_index') { <span class="text-cr-ink-muted"> · Current saved diesel price</span> }
              </p>
            } @else {
              <p class="text-cr-ink-muted">Enter a diesel price per liter to estimate the fuel cost.</p>
            }
            @if (fuel.litres !== null && fuel.distance_km !== null) {
              <p>Fuel for {{ km(fuel.distance_km) }} <strong class="cr-num">{{ litres(fuel.litres) }}</strong>
                @if (fuel.cost_cents !== null) { <strong class="cr-num"> · {{ pesos(fuel.cost_cents) }}</strong> }
              </p>
            }
            @if (canUseFuelInputs(fuel)) {
              <button type="button" [class]="actionClass" (click)="useFuelInputs.emit(fuel)">Use suggested fuel inputs</button>
            }
          }
          @if (result.analysis) {
            <p>{{ result.analysis }}</p>
          }
          @if (result.analysis_notice) {
            <p class="text-cr-ink-muted">{{ result.analysis_notice }}</p>
          }
        } @else if (error(); as message) {
          <p role="alert" class="text-cr-red">{{ message }}</p>
        } @else if (!ready()) {
          <p class="text-cr-ink-muted">Add the route or planned kilometers to run a projection.</p>
        }
      </div>
    </section>
  `,
})
export class TripAnalyzerPanel {
  private readonly api = inject(TripService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly response = signal<{ draft: TripAnalysisDraft; result?: TripAnalysis; error?: string } | null>(null);

  readonly draft = input.required<TripAnalysisDraft>();
  readonly validInputs = input(true);
  readonly useFuelInputs = output<TripFuelSuggestion>();

  protected readonly km = fmt.km;
  protected readonly litres = fmt.litres;
  protected readonly pesos = fmt.pesos;
  protected readonly actionClass = 'rounded-control border border-cr-line px-3 py-1.5 text-[13px] font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50';
  protected readonly loading = signal(false);
  protected readonly ready = computed(() => {
    const draft = this.draft();
    return this.validInputs() && (draft.distance_km !== null || Boolean(draft.origin && draft.destination));
  });
  protected readonly result = computed(() => this.response()?.draft === this.draft() ? this.response()?.result : null);
  protected readonly error = computed(() => this.response()?.draft === this.draft() ? this.response()?.error : null);

  protected sourceLabel(result: TripAnalysis): string {
    switch (result.distance_source) {
      case 'route_history': return `Median from ${result.sample_count} completed ${result.sample_count === 1 ? 'trip' : 'trips'} on this route`;
      case 'planned': return 'Based on the planned distance you entered';
      case 'road': return 'Based on the mapped road route';
      case 'route_estimate': return 'Approximate road distance based on the two pins';
      default: return '';
    }
  }

  protected fuelSource(fuel: TripFuelSuggestion): string | null {
    const samples = `${fuel.sample_count} completed ${fuel.sample_count === 1 ? 'trip' : 'trips'}`;
    switch (fuel.efficiency_source) {
      case 'vehicle_history': return `Median from ${samples} for this vehicle`;
      case 'truck_size_history': return `Median from ${samples} for this truck size`;
      case 'planning_assumption': return `Planning assumption for ${fuel.truck_size_cbm} CBM`;
      default: return null;
    }
  }

  protected canUseFuelInputs(fuel: TripFuelSuggestion): boolean {
    const draft = this.draft();
    return (draft.projected_km_per_litre === null && fuel.km_per_litre !== null)
      || (draft.projected_fuel_price_cents === null && fuel.price_per_litre_cents !== null);
  }

  protected analyze(includeAi: boolean): void {
    if (this.loading() || !this.validInputs() || (includeAi && !this.ready())) return;

    const draft = this.draft();
    this.response.set(null);
    this.loading.set(true);
    this.api.analyze(draft, includeAi).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (result) => {
        this.response.set({ draft, result });
        this.loading.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.response.set({ draft, error: error.error?.message ?? 'Could not analyze the trip. Please try again.' });
        this.loading.set(false);
      },
    });
  }
}
