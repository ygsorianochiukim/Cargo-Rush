import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { catchError, defer, forkJoin, of, Subscription, switchMap, timeout } from 'rxjs';
import estimateTerms from '../../../../../CargoApi/resources/data/estimate-terms.json';
import { FreightChargeSchedule } from './freight-charge-schedule';

import { TripLocation } from '../../models/geo/geo.model';
import { PricingZone, QuoteBreakdown, QuoteRequest, QuoteRoute, QuoteRoutePins, TruckCategory, TruckSize, pricingZonesForClass } from '../../models/pricing/pricing.model';
import { GoogleMapsService } from '../../services/geo/google-maps.service';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { allPages } from '../../services/shared/all-pages';
import { quotationsOrigin } from '../../services/shared/site-origins';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { LocationField } from '../../shared/location-field';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { QuoteRouteMap } from './quote-route-map';

@Component({
  selector: 'app-quotations',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, Field, FreightChargeSchedule, LocationField, QuoteRouteMap, ReactiveFormsModule, RouterLink, SkeletonRows],
  templateUrl: './quotations.page.html',
})
export class QuotationsPage {
  private readonly pricingApi = inject(PricingService);
  private readonly googleMaps = inject(GoogleMapsService);
  private readonly rateCard = inject(RateCardService);
  private readonly fb = inject(FormBuilder);
  private readonly destroy = inject(DestroyRef);
  private readonly identity = inject(IdentityService);
  private quoteRequest?: Subscription;
  private routeRequest?: Subscription;

  protected readonly fmt = fmt;
  protected readonly terms = estimateTerms;
  protected readonly quotationsPortal = quotationsOrigin();
  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none';

  protected readonly options = signal<{
    categories: TruckCategory[];
    sizes: TruckSize[];
    cardCbm: number;
    currency: string;
  } | null>(null);
  protected readonly loadError = signal(false);
  protected readonly zones = signal<PricingZone[] | null>(null);
  protected readonly zoneLoadError = signal(false);
  protected readonly quote = signal<QuoteBreakdown | null>(null);
  protected readonly quotedTruck = signal<string | undefined>(undefined);
  protected readonly quoting = signal(false);
  protected readonly quoteError = signal('');
  protected readonly distanceMode = signal<'map' | 'manual'>('map');
  protected readonly pickup = signal<TripLocation>({ place: '', lat: null, lng: null });
  protected readonly delivery = signal<TripLocation>({ place: '', lat: null, lng: null });
  protected readonly routePins = signal<QuoteRoutePins | null>(null);
  protected readonly route = signal<QuoteRoute | null>(null);
  protected readonly routing = signal(false);
  protected readonly canEditSettings = computed(() => this.identity.can('pricing.manage'));
  protected readonly canViewPricing = computed(() => this.identity.can('pricing.view'));
  protected readonly customerPricingEnabled = computed(() => this.identity.customerPricingEnabled?.() === true);
  protected readonly cardDefault = 'rate-card-default';
  protected zoneOverridden = false;

  protected readonly previewForm = this.fb.group({
    distance_km: [null as number | null],
    weight_kg: [null as number | null],
    truck_category_id: [''],
    truck_size_id: [''],
    drop_count: [1],
    pricing_zone_id: [''],
  });

  private readonly truckClass = toSignal(this.previewForm.controls.truck_category_id.valueChanges, { initialValue: '' });
  protected readonly selectableZones = computed(() => pricingZonesForClass(this.zones() ?? [], this.truckClass()));

  constructor() {
    const { truck_category_id, pricing_zone_id } = this.previewForm.controls;
    truck_category_id.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => this.updatePricingZone());
    pricing_zone_id.valueChanges.pipe(takeUntilDestroyed()).subscribe((id) => {
      this.zoneOverridden = !!id;
      this.updatePricingZone();
    });
    this.previewForm.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => this.clearQuote());
    this.loadOptions();
    this.loadZones();
  }

  protected loadOptions(): void {
    this.loadError.set(false);
    forkJoin({
      categories: this.rateCard.truckCategories(true),
      sizes: this.rateCard.truckSizes(true),
      diesel: this.pricingApi.diesel().pipe(catchError(() => of(null))),
    }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: ({ categories, sizes, diesel }) => {
        this.options.set({
          categories: categories.data,
          sizes: sizes.data,
          cardCbm: diesel?.card_cbm ?? 28,
          currency: diesel?.currency ?? 'PHP',
        });
        this.applyRoutePricing();
      },
      error: () => this.loadError.set(true),
    });
  }

  protected loadZones(): void {
    this.zoneLoadError.set(false);
    allPages((query) => this.pricingApi.list({ ...query, status: 'active' }))
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: (zones) => {
          this.zones.set(zones);
          this.updatePricingZone();
        },
        error: () => this.zoneLoadError.set(true),
      });
  }

  protected changeDistanceMode(mode: 'map' | 'manual'): void {
    if (mode === this.distanceMode()) return;
    this.distanceMode.set(mode);
    if (mode === 'map') {
      const { truck_category_id, truck_size_id } = this.previewForm.controls;
      if (truck_category_id.value === this.cardDefault) truck_category_id.setValue('');
      if (truck_size_id.value === this.cardDefault) truck_size_id.setValue('', { emitEvent: false });
    }
    this.loadRoute();
  }

  protected changeLocation(location: 'pickup' | 'delivery', value: TripLocation): void {
    const previous = this[location]();
    this[location].set(value);
    if (previous.lat !== value.lat || previous.lng !== value.lng) {
      this.loadRoute();
    }
  }

  protected loadRoute(): void {
    this.clearQuote();
    this.routeRequest?.unsubscribe();
    this.route.set(null);
    this.updatePricingZone();
    this.routing.set(false);
    const pins = this.distanceMode() === 'map' ? this.validRoutePins() : null;
    this.routePins.set(pins);
    if (!pins) return;

    this.routing.set(true);
    this.routeRequest = this.pricingApi.quoteRoute(pins).pipe(
      timeout(10000),
      catchError(() => of(null)),
      switchMap((route) => route?.distance_source === 'road' ? of(route) : defer(() => this.googleRoute(pins)).pipe(
        timeout(12000),
        catchError(() => of(route)),
      )),
      takeUntilDestroyed(this.destroy),
    ).subscribe((route) => {
      this.route.set(route);
      this.applyRoutePricing();
      this.routing.set(false);
    });
  }

  private applyRoutePricing(): void {
    const category = this.previewForm.controls.truck_category_id;
    if (this.route() && !category.value) {
      const dryGoods = this.options()?.categories.find((option) => option.key === 'dry-goods');
      if (dryGoods) {
        category.setValue(dryGoods.id);
        return;
      }
    }

    this.updatePricingZone();
  }

  private updatePricingZone(): void {
    const control = this.previewForm.controls.pricing_zone_id;
    const zones = this.selectableZones();
    if (this.zoneOverridden && (!this.zones() || zones.some((zone) => zone.id === control.value))) return;
    this.zoneOverridden = false;

    const route = this.route();
    // The API rounds metres up to a whole kilometre and treats the upper bound as exclusive.
    const km = route && this.truckClass() ? Math.ceil(route.distance_m / 1000) : null;
    const preferred = km === null ? undefined : zones.find((zone) =>
      km >= zone.min_km && (zone.max_km === null || km < zone.max_km),
    );
    const id = preferred?.id ?? '';
    if (control.value !== id) {
      control.setValue(id, { emitEvent: false });
      this.clearQuote();
    }
  }

  private validRoutePins(): QuoteRoutePins | null {
    const { lat: fromLat, lng: fromLng } = this.pickup();
    const { lat: toLat, lng: toLng } = this.delivery();
    if (fromLat === null || fromLng === null || toLat === null || toLng === null) return null;
    if (fromLat === toLat && fromLng === toLng) return null;

    return { origin: { lat: fromLat, lng: fromLng }, destination: { lat: toLat, lng: toLng } };
  }

  private async googleRoute(pins: QuoteRoutePins): Promise<QuoteRoute> {
    const { Route } = await this.googleMaps.loadRoutes();
    const { routes } = await Route.computeRoutes({
      ...pins,
      fields: ['distanceMeters', 'path'],
      travelMode: 'DRIVING',
      routingPreference: 'TRAFFIC_UNAWARE',
    });
    const result = routes?.[0];
    if (!result?.distanceMeters || !result.path || result.path.length < 2) {
      throw new Error('No driving route found.');
    }

    return {
      distance_m: result.distanceMeters,
      distance_source: 'driving',
      path: result.path.map(({ lat, lng }) => ({ lat, lng })),
    };
  }

  private clearQuote(): void {
    this.quoteRequest?.unsubscribe();
    this.quote.set(null);
    this.quoteError.set('');
    this.quoting.set(false);
  }

  protected preview(): void {
    if (this.quoting() || this.routing()) return;
    const { distance_km, weight_kg, truck_category_id, truck_size_id, drop_count, pricing_zone_id } =
      this.previewForm.getRawValue();
    const payload: QuoteRequest = {
      weight_kg: weight_kg ?? 0,
      truck_category_id: truck_category_id === this.cardDefault ? null : truck_category_id,
      truck_size_id: truck_size_id === this.cardDefault ? null : truck_size_id,
      pricing_zone_id: this.zoneOverridden ? pricing_zone_id : null,
    };
    if (!Number.isSafeInteger(payload.weight_kg) || (weight_kg ?? 0) < 0) {
      this.quoteError.set('Enter cargo weight as a whole number of kilograms.');
      return;
    }
    if (drop_count === null || !Number.isInteger(drop_count) || drop_count < 1 || drop_count > 1000) {
      this.quoteError.set('Enter a whole number of delivery drops from 1 to 1,000.');
      return;
    }
    payload.drop_count = drop_count;

    if (this.distanceMode() === 'map') {
      const pins = this.routePins();
      if (!pins) {
        const { lat: fromLat, lng: fromLng } = this.pickup();
        const { lat: toLat, lng: toLng } = this.delivery();
        this.quoteError.set(fromLat === null || fromLng === null || toLat === null || toLng === null
          ? 'Pin both pickup and delivery on the map.'
          : 'Choose a delivery location different from pickup.');
        return;
      }
      Object.assign(payload, pins);
      const route = this.route();
      if (route?.distance_source === 'driving') payload.driving_distance_m = route.distance_m;
    } else {
      if (distance_km === null || !Number.isFinite(distance_km) || distance_km < 0) {
        this.quoteError.set('Enter a valid distance in kilometres.');
        return;
      }
      payload.distance_km = distance_km;
    }

    if (!truck_category_id || !truck_size_id) {
      this.quoteError.set('Select a vehicle type and truck size.');
      return;
    }

    this.quote.set(null);
    this.quoteError.set('');
    this.quoting.set(true);
    this.quoteRequest = this.pricingApi
      .quote(payload)
      .pipe(takeUntilDestroyed(this.destroy))
      .subscribe({
        next: (breakdown) => {
          this.quotedTruck.set(this.options()?.sizes.find(size => size.id === truck_size_id)?.name ?? breakdown.bracket?.label);
          this.quote.set(breakdown);
          this.quoting.set(false);
        },
        error: (response: HttpErrorResponse) => {
          this.quoteError.set(response.status === 422
            ? response.error?.message ?? 'Check the route and truck details.'
            : 'Could not calculate the quote. Try again.');
          this.quoting.set(false);
        },
      });
  }

  protected previewIn(zoneId: string): void {
    this.previewForm.controls.pricing_zone_id.setValue(zoneId);
    this.preview();
  }
}
