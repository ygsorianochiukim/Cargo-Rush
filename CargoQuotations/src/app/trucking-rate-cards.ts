import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { money } from '../../../shared/quotations/estimate';
import { FreightChargeSchedule } from './freight-charge-schedule';
import { pricesByDistance, pricesByWeight, routePricingMode } from '../../../shared/quotations/route-rate-settings';
import { RouteOptions, RoutePricing } from './route-pricing';
import { TruckingRateCardLink } from './trucking-rate-card-link';

@Component({
  selector: 'app-trucking-rate-cards',
  imports: [RouterLink, TruckingRateCardLink, FreightChargeSchedule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="page-heading">
      <div><h1>Cargo Rush trucking rates</h1><p>Rates by truck size, cargo weight and road distance</p></div>
      <a routerLink="/rate-cards" class="button secondary">Published freight rates</a>
    </div>
    <section class="card panel catalog" aria-label="Cargo Rush trucking rates">
      @if (loading()) {
        <p class="muted" role="status">Loading trucking rates…</p>
      } @else if (failed()) {
        <p class="error" role="alert">Could not load trucking rates.</p>
        <button type="button" class="button secondary" (click)="load()">Retry</button>
      } @else if (!rates().length) {
        <p class="muted">No route trucking rates are available.</p>
      } @else {
        <p class="muted">When both weight and distance prices are listed, both apply.
          We charge per km beyond the included distance, or from the first km if no distance is included.</p>
        <div class="table-scroll">
          <table aria-label="Trucking rates by vehicle">
            <thead><tr>
              <th scope="col">Vehicle</th>
              <th scope="col">Truck size</th>
              <th scope="col" class="number">Included weight</th>
              <th scope="col" class="number">Per extra kg</th>
              <th scope="col" class="number">Included distance</th>
              <th scope="col" class="number">Per km</th>
              <th scope="col" class="number">Action</th>
            </tr></thead>
            <tbody>
              @for (rate of rates(); track rate.id) {
                <tr>
                  <th scope="row">{{ rate.name }}</th>
                  <td>{{ rate.cbm ? rate.cbm + ' CBM' : '—' }}</td>
                  <td class="number">
                    @if (rate.weight; as weight) {
                      {{ quantity.format(weight.included_grams / 1000) }} kg · <strong>{{ formatMoney(weight.base_cents) }}</strong>
                    } @else { — }
                  </td>
                  <td class="number">{{ rate.weight ? formatMoney(rate.weight.per_kg_cents) : '—' }}</td>
                  <td class="number">
                    @if (rate.distance; as distance) {
                      {{ quantity.format(distance.included_metres / 1000) }} km · <strong>{{ formatMoney(distance.base_cents) }}</strong>
                    } @else { — }
                  </td>
                  <td class="number">{{ rate.perKm !== null ? formatMoney(rate.perKm) : '—' }}</td>
                  <td class="number"><a class="table-action" routerLink="/quotations"
                    [attr.aria-label]="'Quote ' + rate.name" [queryParams]="{ mode: 'truck', truckSize: rate.id }">Quote</a></td>
                </tr>
              }
            </tbody>
          </table>
        </div>
        <div class="form-actions">
          <a appTruckingRateCard [downloadPdf]="true" class="button secondary">Download pricing PDF</a>
        </div>
      }
      <app-freight-charge-schedule mode="truck" />
    </section>
  `,
})
export class TruckingRateCards {
  private readonly pricing = inject(RoutePricing);
  private readonly destroy = inject(DestroyRef);

  private readonly trucks = signal<RouteOptions['truck_sizes']>([]);
  protected readonly loading = signal(true);
  protected readonly failed = signal(false);
  protected readonly quantity = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 });
  protected readonly formatMoney = (cents: number) => money.format(cents / 100);
  protected readonly rates = computed(() => this.trucks().map((truck) => {
    const mode = routePricingMode(truck);
    return {
      id: truck.id,
      name: truck.name,
      cbm: truck.cbm,
      weight: pricesByWeight(mode) ? truck.quotation_weight_tier : null,
      distance: pricesByDistance(mode) ? truck.quotation_distance_tier : null,
      perKm: pricesByDistance(mode) ? truck.quotation_per_km_cents : null,
    };
  }));

  constructor() {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    this.failed.set(false);
    try {
      const { truck_sizes } = await this.pricing.getOptions();
      if (!this.destroy.destroyed) this.trucks.set(truck_sizes);
    } catch {
      if (!this.destroy.destroyed) this.failed.set(true);
    } finally {
      if (!this.destroy.destroyed) this.loading.set(false);
    }
  }
}
