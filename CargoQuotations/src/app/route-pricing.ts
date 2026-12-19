import { DOCUMENT } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { inject, Injectable, signal } from '@angular/core';
import { importLibrary, setOptions } from '@googlemaps/js-api-loader';
import { firstValueFrom } from 'rxjs';
import { Estimate, QuoteDetails, RoutePricingRecord } from '../../../shared/quotations/estimate';
import {
  drivingRoadRoute, MeasuredRoadRoute, RoutePoint,
} from '../../../shared/quotations/road-route';
import { calculateRouteCharges } from '../../../shared/quotations/route-charges';
import { pricesByWeight, routePricingMode, RouteRateSettings } from '../../../shared/quotations/route-rate-settings';
import { portalApiOrigin } from './portal-api-origin';

export interface NamedRoutePoint extends RoutePoint {
  place: string;
}

export interface TruckRate extends RouteRateSettings {
  id: string;
  name: string;
  cbm: number | null;
}

export interface RouteOptions {
  origin: { place: string; lat: number | null; lng: number | null };
  truck_sizes: TruckRate[];
  max_drop_offs: number;
  truck_routing_available: boolean;
}

export interface RouteMapLibraries {
  mapId: string;
  maps: google.maps.MapsLibrary;
  marker: google.maps.MarkerLibrary;
  core: google.maps.CoreLibrary;
}

@Injectable({ providedIn: 'root' })
export class RoutePricing {
  private readonly http = inject(HttpClient);
  private readonly document = inject(DOCUMENT);
  private readonly base = portalApiOrigin(this.document);
  private libraries?: Promise<RouteMapLibraries>;
  private readonly authFailed = signal(false);
  readonly authenticationFailed = this.authFailed.asReadonly();

  getOptions(): Promise<RouteOptions> {
    return this.get<RouteOptions>('quotations/route-options');
  }

  loadMap(): Promise<RouteMapLibraries> {
    return this.libraries ??= this.initializeMap().catch((error: unknown) => {
      this.libraries = undefined;
      throw error;
    });
  }

  async search(term: string, bounds?: google.maps.LatLngBounds): Promise<NamedRoutePoint[]> {
    await this.loadMap();
    const { Place } = await importLibrary('places');
    const { places } = await Place.searchByText({
      textQuery: term,
      fields: ['displayName', 'formattedAddress', 'location'],
      locationBias: bounds,
      region: 'ph',
      maxResultCount: 5,
    });
    return places.flatMap((place) => place.location
      ? [{ place: [place.displayName, place.formattedAddress].filter(Boolean).join(' · '), ...place.location.toJSON() }]
      : []);
  }

  async measure(points: NamedRoutePoint[], tryTruckRouting: boolean): Promise<MeasuredRoadRoute> {
    const stops = points.map(({ lat, lng }) => ({ lat, lng }));
    if (tryTruckRouting) {
      const { data } = await firstValueFrom(this.http.post<{ data: { route: Omit<MeasuredRoadRoute, 'source'> | null } }>(
        this.url('quotations/road-route'), { stops },
      ));
      if (data.route) return { ...data.route, source: 'truck' };
    }
    await this.loadMap();
    if (this.authFailed()) throw new Error('Google Maps authorization failed.');
    const { Route } = await importLibrary('routes');
    return drivingRoadRoute(Route, stops);
  }

  private async initializeMap(): Promise<RouteMapLibraries> {
    const config = await this.get<{ api_key: string; map_id: string } | null>('maps/config');
    if (!config) throw new Error('Google Maps is not configured.');
    const browser = this.document.defaultView as (Window & { gm_authFailure?: () => void }) | null;
    if (browser) browser.gm_authFailure = () => this.authFailed.set(true);
    setOptions({ key: config.api_key, v: 'weekly' });
    const [maps, marker, core] = await Promise.all([
      importLibrary('maps'), importLibrary('marker'), importLibrary('core'),
    ]);
    return { maps, marker, core, mapId: config.map_id };
  }

  private async get<T>(path: string): Promise<T> {
    const { data } = await firstValueFrom(this.http.get<{ data: T }>(this.url(path)));
    return data;
  }

  private url(path: string): string {
    return `${this.base}/api/v1/${path}`;
  }
}

export function routeEstimate(
  rate: TruckRate, route: MeasuredRoadRoute, points: NamedRoutePoint[], customer: string, details: QuoteDetails, grams: number | null,
): Estimate | null {
  const charges = calculateRouteCharges(rate, route.metres, grams);
  if (!charges) return null;

  const start = points[0].place;
  const end = points[points.length - 1].place;
  const mode = routePricingMode(rate);
  const byWeight = pricesByWeight(mode);
  const weight = byWeight && grams !== null ? ` · ${new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 }).format(grams / 1000)} kg` : '';
  const routePricing: RoutePricingRecord | undefined = mode === 'weight' ? { basis: 'weight' }
    : rate.quotation_per_km_cents === null ? undefined
      : { basis: mode === 'combined' ? 'combined' : 'distance', perKmCents: rate.quotation_per_km_cents, includedMetres: rate.quotation_distance_tier?.included_metres };
  const distanceSource = route.source === 'truck' ? 'OpenRouteService truck routing' : 'Google Maps driving directions';
  const truckLabel = rate.cbm ? `${rate.name} · ${rate.cbm} CBM` : rate.name;
  const total = charges.totalCents / 100;
  return {
    mode: 'truck', service: 'Route trucking', truckName: rate.name, truckSizeId: rate.id, customer,
    route: `${start} → ${end}`, shipment: `${truckLabel}${weight}`,
    lines: charges.lines.map(({ kind, label, basis, cents }) => ({
      label, basis, amount: cents / 100,
      source: kind === 'weight' ? `Cargo Rush weight pricing for ${truckLabel}` : `${distanceSource} · Cargo Rush rates for ${truckLabel}`,
    })),
    subtotal: total, total, vat: 0, notes: [], rateSource: 'Cargo Rush route quotation rates',
    routeStops: points.slice(1).map((point) => point.place),
    routePins: points.map(({ lat, lng }) => ({ lat, lng })),
    routeMetres: Math.round(route.metres),
    routeLegMetres: route.legs,
    routeSource: route.source,
    routePricing,
    details: { ...details, pickupAddress: start, deliveryAddress: end },
  };
}
