import { DOCUMENT } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { inject, Injectable, signal } from '@angular/core';
import { importLibrary, setOptions } from '@googlemaps/js-api-loader';
import { firstValueFrom } from 'rxjs';
import { Estimate, money, QuoteDetails } from '../../../shared/quotations/estimate';
import {
  drivingRoadRoute, MeasuredRoadRoute, routeFareCents, RoutePoint,
} from '../../../shared/quotations/road-route';
import { portalApiOrigin } from './portal-api-origin';

export interface NamedRoutePoint extends RoutePoint {
  place: string;
}

export interface TruckRate {
  id: string;
  name: string;
  cbm: number | null;
  quotation_per_km_cents: number;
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
  rate: TruckRate, route: MeasuredRoadRoute, points: NamedRoutePoint[], customer: string, details: QuoteDetails,
): Estimate {
  const start = points[0].place;
  const end = points[points.length - 1].place;
  const distance = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 }).format(route.metres / 1000);
  const distanceSource = route.source === 'truck' ? 'OpenRouteService truck routing' : 'Google Maps driving directions';
  const truckLabel = rate.cbm ? `${rate.name} · ${rate.cbm} CBM` : rate.name;
  const total = routeFareCents(route.metres, rate.quotation_per_km_cents) / 100;
  return {
    mode: 'truck', service: 'Route trucking', customer,
    route: `${start} → ${end}`, shipment: `${truckLabel} · ${distance} km one way`,
    lines: [{
      label: 'Road distance charge',
      amount: total,
      basis: `${distance} km × ${money.format(rate.quotation_per_km_cents / 100)}/km`,
      source: `${distanceSource} · Cargo Rush per-kilometre rate for ${truckLabel}`,
    }],
    subtotal: total, total, vat: 0, notes: [], rateSource: 'Cargo Rush route quotation rates',
    routeStops: points.slice(1).map((point) => point.place),
    routePins: points.map(({ lat, lng }) => ({ lat, lng })),
    routeMetres: Math.round(route.metres),
    details: { ...details, pickupAddress: start, deliveryAddress: end },
  };
}
