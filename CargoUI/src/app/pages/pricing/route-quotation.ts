import { CurrencyPipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import estimateTerms from '../../../../../CargoApi/resources/data/estimate-terms.json';
import { FreightChargeSchedule } from './freight-charge-schedule';

import { calculateRouteCharges, hasRoutePricing } from '../../../../../shared/quotations/route-charges';
import { maxRouteWeightKg, pricesByWeight, routePricingMode, routePricingSummary, routeWeightGrams } from '../../../../../shared/quotations/route-rate-settings';
import { GeoPoint, TripLocation } from '../../models/geo/geo.model';
import { QuoteRoutePins } from '../../models/pricing/pricing.model';
import {
  MeasuredRoute, RouteQuotationOptions, RouteQuotationService,
} from '../../services/pricing/route-quotation.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { Icon } from '../../shared/icon';
import { LocationField } from '../../shared/location-field';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { QuoteRouteMap } from './quote-route-map';

const blankLocation = (): TripLocation => ({ place: '', lat: null, lng: null });

interface DropOff {
  id: number;
  location: TripLocation;
}

@Component({
  selector: 'app-route-quotation',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, CurrencyPipe, DecimalPipe, ErrorState, Field, FreightChargeSchedule, Icon, LocationField, QuoteRouteMap, RouterLink, SkeletonRows],
  templateUrl: './route-quotation.html',
})
export class RouteQuotation {
  readonly canManage = input(false);

  private readonly api = inject(RouteQuotationService);
  private readonly destroy = inject(DestroyRef);
  private nextId = 1;
  protected readonly options = signal<RouteQuotationOptions | null>(null);
  protected readonly loadError = signal(false);
  protected readonly origin = signal<TripLocation>(blankLocation());
  private customStart = blankLocation();
  protected readonly dropOffs = signal<DropOff[]>([{ id: 0, location: blankLocation() }]);
  protected readonly truckSizeId = signal('');
  protected readonly weightKg = signal<number | null>(null);
  protected readonly maxWeightKg = maxRouteWeightKg;
  protected readonly pricingSummary = routePricingSummary;
  protected readonly terms = estimateTerms;
  protected readonly route = signal<MeasuredRoute | null>(null);
  protected readonly routeError = signal('');
  protected readonly busy = signal(false);

  protected readonly pricedSizes = computed(() =>
    this.options()?.truck_sizes.filter(hasRoutePricing) ?? []);
  protected readonly truck = computed(() => this.pricedSizes().find((size) => size.id === this.truckSizeId()));
  protected readonly byWeight = computed(() => {
    const truck = this.truck();
    return truck ? pricesByWeight(routePricingMode(truck)) : false;
  });
  protected readonly charges = computed(() => {
    const route = this.route();
    const truck = this.truck();
    return route && truck ? calculateRouteCharges(truck, route.metres, routeWeightGrams(this.weightKg())) : null;
  });
  protected readonly points = computed(() => {
    const locations = [this.origin(), ...this.dropOffs().map((dropOff) => dropOff.location)];
    return locations.every((location): location is GeoPoint => location.lat !== null && location.lng !== null)
      ? locations : null;
  });
  protected readonly stopPins = computed(() => this.points()?.slice(1) ?? []);
  protected readonly pins = computed<QuoteRoutePins | null>(() => {
    const points = this.points();
    return points ? { origin: points[0], destination: points[points.length - 1] } : null;
  });

  constructor() {
    this.load();
  }

  protected load(): void {
    this.loadError.set(false);
    this.api.options().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (options) => {
        this.options.set(options);
        if (options.origin.lat !== null && options.origin.lng !== null) this.origin.set(options.origin);
        if (this.pricedSizes().length === 1) this.truckSizeId.set(this.pricedSizes()[0].id);
      },
      error: () => this.loadError.set(true),
    });
  }

  protected updateOrigin(location: TripLocation): void {
    if (location !== this.options()?.origin) this.customStart = location;
    this.origin.set(location);
    this.clearRoute();
  }

  protected toggleStart(useCompany: boolean): void {
    const settings = this.options();
    if (settings) this.updateOrigin(useCompany ? settings.origin : this.customStart);
  }

  protected updateStop(id: number, location: TripLocation): void {
    this.dropOffs.update((stops) => stops.map((stop) => stop.id === id ? { id, location } : stop));
    this.clearRoute();
  }

  protected addStop(): void {
    if (this.dropOffs().length >= (this.options()?.max_drop_offs ?? 0)) return;
    this.dropOffs.update((stops) => [...stops, { id: this.nextId++, location: blankLocation() }]);
    this.clearRoute();
  }

  protected removeStop(id: number): void {
    if (this.dropOffs().length <= 1) return;
    this.dropOffs.update((stops) => stops.filter((stop) => stop.id !== id));
    this.clearRoute();
  }

  protected moveStop(index: number, direction: -1 | 1): void {
    const stops = [...this.dropOffs()];
    const other = index + direction;
    if (other < 0 || other >= stops.length) return;
    [stops[index], stops[other]] = [stops[other], stops[index]];
    this.dropOffs.set(stops);
    this.clearRoute();
  }

  protected selectTruck(id: string): void {
    this.truckSizeId.set(id);
    this.routeError.set('');
  }

  protected updateWeight(kg: number): void {
    this.weightKg.set(Number.isFinite(kg) ? kg : null);
    this.routeError.set('');
  }

  protected async calculate(event: Event): Promise<void> {
    event.preventDefault();
    const points = this.points();
    const options = this.options();
    const truck = this.truck();
    if (!options || this.busy() || !truck) return;
    if (this.byWeight() && routeWeightGrams(this.weightKg()) === null) {
      this.routeError.set('Enter the total cargo weight in kilograms.');
      return;
    }
    this.clearRoute();
    if (!points) {
      this.routeError.set('Choose a map pin for the starting point and each drop-off.');
      return;
    }
    if (points.some((point, index) => index > 0
      && point.lat === points[index - 1].lat && point.lng === points[index - 1].lng)) {
      this.routeError.set('Move consecutive stops to different map points.');
      return;
    }

    this.busy.set(true);
    try {
      const route = await this.api.measure(points.map(({ lat, lng }) => ({ lat, lng })), options.truck_routing_available);
      if (!this.destroy.destroyed && this.points() === points) this.route.set(route);
    } catch {
      if (!this.destroy.destroyed && this.points() === points) {
        this.routeError.set('Could not measure a road route through these pins. Check the pins and try again.');
      }
    } finally {
      if (!this.destroy.destroyed) this.busy.set(false);
    }
  }

  private clearRoute(): void {
    this.route.set(null);
    this.routeError.set('');
  }
}
