import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { catchError, forkJoin, map, of, startWith, switchMap } from 'rxjs';

import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { fmt } from '../../shared/format';
import { ErrorState } from '../../shared/states';

interface DefaultRate {
  id: string;
  band: string;
  label: string;
  truck: string;
  base: string;
  perKm: string;
  perKg: string;
  minimum: string;
}

@Component({
  selector: 'app-default-pricing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DataTable, ErrorState, RouterLink],
  template: `
    <app-card heading="Distance-based rates" icon="tag" [padded]="false">
      <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-cr-line px-4 py-3">
        <p class="text-sm text-cr-ink-muted">Company-wide rates by distance band and truck. A trip quote uses the route, load, and current diesel price.</p>
        <a routerLink="/quotations" [queryParams]="{ pricing: 'distance' }" class="text-sm font-semibold text-cr-blue hover:underline">Calculate a trip quote</a>
      </div>
      @if (rows() === false) {
        <app-error-state message="Could not load default pricing." (retry)="reload()" />
      } @else {
        <app-data-table [columns]="columns" [rows]="rows() || null" [minWidth]="780"
          searchPlaceholder="Search distance bands and trucks" emptyIcon="tag" emptyTitle="No default rates configured"
          emptyBody="Active pricing bands appear here when they have a rate." />
      }
    </app-card>
  `,
})
export class DefaultPricing {
  private readonly pricing = inject(PricingService);
  private readonly rateCard = inject(RateCardService);
  private readonly version = signal(0);

  protected readonly rows = toSignal(toObservable(this.version).pipe(
    switchMap(() => forkJoin({
      zones: allPages((query) => this.pricing.list({ ...query, status: 'active' })),
      categories: this.rateCard.truckCategories(),
      sizes: this.rateCard.truckSizes(),
      diesel: this.pricing.diesel(),
    }).pipe(
      map(({ zones, categories, sizes, diesel }) => {
        const categoryName = new Map(categories.data.map(({ id, name }) => [id, name]));
        const sizeCbm = new Map(sizes.data.map(({ id, cbm }) => [id, cbm]));
        const money = (cents: number) => fmt.pesos(cents, diesel.currency);

        return zones.flatMap((zone) => zone.brackets.map((rate): DefaultRate => {
          const category = rate.truck_category_id ?? zone.truck_category_id ?? '';
          const cbm = sizeCbm.get(rate.truck_size_id ?? '');
          return {
            id: rate.id,
            band: `${zone.code} · ${zone.name} · ${rate.range || zone.band}`,
            label: rate.label,
            truck: [categoryName.get(category) ?? (category ? 'Assigned class' : 'Any class'), cbm ? `${cbm} CBM` : null].filter(Boolean).join(' · '),
            base: money(rate.base_cents),
            perKm: rate.per_km_cents ? money(rate.per_km_cents) : '—',
            perKg: rate.per_kg_cents ? money(rate.per_kg_cents) : '—',
            minimum: rate.minimum_cents ? money(rate.minimum_cents) : '—',
          };
        }));
      }),
      startWith(null),
      catchError(() => of(false as const)),
    )),
  ), { initialValue: null });

  protected readonly columns: Column<DefaultRate>[] = [
    { label: 'Distance band', kind: 'strong', value: (rate) => rate.band, sub: (rate) => rate.label },
    { label: 'Truck', value: (rate) => rate.truck },
    { label: 'Base rate', kind: 'num', value: (rate) => rate.base },
    { label: 'Per km', kind: 'num', value: (rate) => rate.perKm },
    { label: 'Per kg', kind: 'num', value: (rate) => rate.perKg },
    { label: 'Minimum', kind: 'num', value: (rate) => rate.minimum },
  ];

  protected reload(): void {
    this.version.update((version) => version + 1);
  }
}
