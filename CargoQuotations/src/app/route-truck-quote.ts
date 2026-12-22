import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, output, signal } from '@angular/core';
import { Estimate, QuoteDetails } from '../../../shared/quotations/estimate';
import { MeasuredRoadRoute } from '../../../shared/quotations/road-route';
import { hasRoutePricing } from '../../../shared/quotations/route-charges';
import { maxRouteWeightKg, pricesByWeight, routePricingMode, routePricingSummary, routeWeightGrams } from '../../../shared/quotations/route-rate-settings';
import { QuotationRateSettings } from './quotation-rate-settings';
import { QuotationSettings } from './quotation-settings-api';
import { RouteMap } from './route-map';
import { NamedRoutePoint, routeEstimate, RouteOptions, RoutePricing } from './route-pricing';
import { TruckingRateCardLink } from './trucking-rate-card-link';

interface Stop {
  id: number;
  point: NamedRoutePoint | null;
}

@Component({
  selector: 'app-route-truck-quote',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouteMap, QuotationRateSettings, TruckingRateCardLink],
  templateUrl: './route-truck-quote.html',
})
export class RouteTruckQuote {
  readonly details = input.required<QuoteDetails>();
  readonly customer = input('');
  readonly initialTruckId = input('');
  readonly calculated = output<Estimate | null>();

  private readonly pricing = inject(RoutePricing);
  private readonly destroy = inject(DestroyRef);
  private nextId = 2;
  protected readonly options = signal<RouteOptions | null>(null);
  private customStart: NamedRoutePoint | null = null;
  protected readonly loadError = signal(false);
  protected readonly stops = signal<Stop[]>([{ id: 0, point: null }, { id: 1, point: null }]);
  protected readonly active = signal(1);
  protected readonly truckId = signal('');
  protected readonly weightKg = signal<number | null>(null);
  protected readonly maxWeightKg = maxRouteWeightKg;
  protected readonly route = signal<MeasuredRoadRoute | null>(null);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly settingsOpened = signal(false);
  protected readonly pricingSummary = routePricingSummary;
  protected readonly truck = computed(() => this.options()?.truck_sizes.find(({ id }) => id === this.truckId()));
  protected readonly byWeight = computed(() => {
    const truck = this.truck();
    return truck ? pricesByWeight(routePricingMode(truck)) : false;
  });
  protected readonly pins = computed(() => this.stops().flatMap(({ point }, index) => point
    ? [{ point, label: this.label(index), glyph: index === 0 ? 'S' : String(index) }] : []));
  protected readonly activeLabel = computed(() => this.label(this.stops().findIndex(({ id }) => id === this.active())).toLowerCase());

  constructor() {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loadError.set(false);
    try {
      const options = await this.pricing.getOptions();
      if (this.destroy.destroyed) return;
      const { place, lat, lng } = options.origin;
      if (!this.options()) {
        if (lat !== null && lng !== null) {
          this.stops.update(([start, ...drops]) => [{ ...start, point: { place, lat, lng } }, ...drops]);
        } else {
          this.active.set(0);
        }
      }
      this.options.set(options);
      if (!this.truck()) {
        const requested = options.truck_sizes.find(({ id }) => id === this.initialTruckId());
        this.truckId.set(requested?.id ?? (options.truck_sizes.length === 1 ? options.truck_sizes[0].id : ''));
      }
    } catch {
      if (!this.destroy.destroyed) this.loadError.set(true);
    }
  }

  protected label(index: number): string {
    return index === 0 ? 'Starting point' : `Drop-off ${index}`;
  }

  protected pick(point: NamedRoutePoint): void {
    if (this.busy()) return;
    const pickingStart = this.active() === 0;
    this.stops.update((stops) => stops.map((stop) => stop.id === this.active() ? { ...stop, point } : stop));
    if (pickingStart) {
      if (!this.startsAtCompany()) this.customStart = point;
      this.active.set(this.stops().find(stop => !stop.point)?.id ?? 0);
    }
    this.invalidateRoute();
  }

  protected readonly startsAtCompany = computed(() => {
    const start = this.stops()[0].point;
    const origin = this.options()?.origin;
    return !!start && start.lat === origin?.lat && start.lng === origin.lng;
  });

  protected toggleStart(useCompany: boolean): void {
    const origin = this.options()?.origin;
    if (!origin || origin.lat === null || origin.lng === null) return;
    const { place, lat, lng } = origin;
    const point = useCompany ? { place, lat, lng } : this.customStart;
    this.stops.update(([start, ...drops]) => [{ ...start, point }, ...drops]);
    this.active.set(useCompany ? (this.stops().find(stop => !stop.point) ?? this.stops()[1]).id : 0);
    this.invalidateRoute();
  }

  protected addDrop(): void {
    if (this.stops().length - 1 >= (this.options()?.max_drop_offs ?? 0)) return;
    const id = this.nextId++;
    this.stops.update((stops) => [...stops, { id, point: null }]);
    this.active.set(id);
    this.invalidateRoute();
  }

  protected removeDrop(id: number): void {
    if (id === 0 || this.stops().length <= 2) return;
    this.stops.update((stops) => stops.filter((stop) => stop.id !== id));
    if (this.active() === id) this.active.set(this.stops()[this.stops().length - 1].id);
    this.invalidateRoute();
  }

  protected moveDrop(index: number, offset: -1 | 1): void {
    const stops = [...this.stops()];
    const target = index + offset;
    if (index <= 0 || target <= 0 || target >= stops.length) return;
    [stops[index], stops[target]] = [stops[target], stops[index]];
    this.stops.set(stops);
    this.invalidateRoute();
  }

  protected selectTruck(id: string): void {
    this.truckId.set(id);
    this.error.set('');
    this.emitEstimate();
  }

  protected updateWeight(kg: number): void {
    this.weightKg.set(Number.isFinite(kg) ? kg : null);
    this.error.set('');
    this.emitEstimate();
  }

  protected openRateSettings(dialog: HTMLDialogElement): void {
    this.settingsOpened.set(true);
    dialog.showModal();
  }

  protected refreshRates(settings: QuotationSettings): void {
    const options = this.options();
    if (!options) return;

    const truckSizes = settings.truck_sizes.filter(hasRoutePricing);
    this.options.set({ ...options, truck_sizes: truckSizes });
    const current = this.truck() ?? (truckSizes.length === 1 ? truckSizes[0] : undefined);
    this.selectTruck(current?.id ?? '');
  }

  protected async calculate(event: Event): Promise<void> {
    event.preventDefault();
    const options = this.options();
    const truck = this.truck();
    if (!options || !truck || this.busy()) return;
    this.error.set('');
    if (this.byWeight() && routeWeightGrams(this.weightKg()) === null) {
      this.error.set('Enter the total cargo weight in kilograms.');
      return;
    }
    const points = this.points();
    if (!points) {
      this.error.set('Pin the starting point and every drop-off on the map.');
      return;
    }
    if (points.some(({ lat, lng }, index) => index > 0 && lat === points[index - 1].lat && lng === points[index - 1].lng)) {
      this.error.set('Move consecutive stops to different map points.');
      return;
    }
    this.busy.set(true);
    try {
      const road = this.route() ?? await this.pricing.measure(points, options.truck_routing_available);
      if (this.destroy.destroyed) return;
      this.route.set(road);
      this.emitEstimate();
    } catch {
      if (!this.destroy.destroyed) this.error.set('Could not measure a road route through these pins. Check the stops and try again.');
    } finally {
      if (!this.destroy.destroyed) this.busy.set(false);
    }
  }

  private points(): NamedRoutePoint[] | null {
    const points = this.stops().map(({ point }) => point);
    return points.every((point): point is NamedRoutePoint => point !== null) ? points : null;
  }

  private emitEstimate(): void {
    const route = this.route();
    const truck = this.truck();
    const points = this.points();
    this.calculated.emit(route && truck && points
      ? routeEstimate(truck, route, points, this.customer().trim(), this.details(), routeWeightGrams(this.weightKg()))
      : null);
  }

  private invalidateRoute(): void {
    this.route.set(null);
    this.error.set('');
    this.calculated.emit(null);
  }
}
