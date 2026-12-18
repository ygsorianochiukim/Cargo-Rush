import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';

import { drivingRoadRoute, MeasuredRoadRoute } from '../../../../../shared/quotations/road-route';
import { Coordinates, TripLocation } from '../../models/geo/geo.model';
import { GoogleMapsService } from '../geo/google-maps.service';
import { ApiService } from '../shared/api.service';

export interface RouteQuotationRate {
  id: string;
  quotation_per_km_cents: number | null;
}

export interface RouteQuotationTruckSize extends RouteQuotationRate {
  name: string;
  cbm: number | null;
}

export interface RouteQuotationOptions {
  origin: TripLocation;
  truck_sizes: RouteQuotationTruckSize[];
  max_drop_offs: number;
  truck_routing_available: boolean;
  used_by_portal?: boolean;
}

export type MeasuredRoute = MeasuredRoadRoute;

@Injectable({ providedIn: 'root' })
export class RouteQuotationService {
  private readonly api = inject(ApiService);
  private readonly googleMaps = inject(GoogleMapsService);

  options() {
    return this.api.get<RouteQuotationOptions>('pricing/route-quotation');
  }

  saveRates(rates: RouteQuotationRate[]) {
    return this.api.put<RouteQuotationOptions>('pricing/route-quotation', { rates });
  }

  async measure(stops: Coordinates[], preferTruckRoute: boolean): Promise<MeasuredRoute> {
    if (preferTruckRoute) {
      const result = await firstValueFrom(this.api.post<{ route: Omit<MeasuredRoute, 'source'> | null }>(
        'pricing/route-quotation/route', { stops },
      ));
      if (result.route) return { ...result.route, source: 'truck' };
    }

    const { Route } = await this.googleMaps.loadRoutes();
    return drivingRoadRoute(Route, stops);
  }
}
