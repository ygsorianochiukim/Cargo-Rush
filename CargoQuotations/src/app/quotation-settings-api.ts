import { DOCUMENT } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, InjectionToken, signal } from '@angular/core';
import { map, Observable, switchMap, tap, throwError } from 'rxjs';
import { NewRouteVehicle, RouteRateChange } from '../../../shared/quotations/route-rate-settings';
import { portalApiOrigin } from './portal-api-origin';
import { RouteOptions } from './route-pricing';

export const TRUCKING_CHARGE_REVISION = new InjectionToken('Trucking charge revision', {
  providedIn: 'root', factory: () => signal(0),
});

export interface TruckingChargeField {
  id: string;
  truck_id?: string;
  key?: string;
  label: string;
  unit: 'money' | 'percent' | 'count';
  value: number | null;
  sample?: number;
}

export interface TruckingChargeGroup {
  title: string;
  terms: { label: string; notation: string; truck_id?: string; cbm?: number | null }[];
  fields: TruckingChargeField[];
}

export interface QuotationSettings extends RouteOptions {
  trucking_charges?: TruckingChargeGroup[];
}

@Injectable({ providedIn: 'root' })
export class QuotationSettingsApi {
  private readonly chargeRevision = inject(TRUCKING_CHARGE_REVISION);
  private readonly http = inject(HttpClient);
  private readonly document = inject(DOCUMENT);
  private readonly origin = portalApiOrigin(this.document);
  private readonly settingsUrl = `${this.origin}/api/v1/quotations/settings`;
  private readonly credentials = { withCredentials: true, headers: { Accept: 'application/json' } } as const;

  load(): Observable<QuotationSettings> {
    return this.http.get<{ data: QuotationSettings }>(this.settingsUrl, this.credentials).pipe(map(({ data }) => data));
  }

  save(rates: RouteRateChange[], newVehicles: NewRouteVehicle[] = []): Observable<QuotationSettings> {
    const body = { rates, ...(newVehicles.length ? { new_truck_sizes: newVehicles } : {}) };
    return this.withCsrf((options) =>
      this.http.put<{ data: QuotationSettings }>(this.settingsUrl, body, options),
    ).pipe(map(({ data }) => data));
  }

  saveTruckingCharges(values: Record<string, number | null>): Observable<TruckingChargeGroup[]> {
    return this.withCsrf((options) =>
      this.http.put<{ data: TruckingChargeGroup[] }>(`${this.settingsUrl}/trucking-charges`, { values }, options),
    ).pipe(map(({ data }) => data), tap(() => this.chargeRevision.update(value => value + 1)));
  }

  signIn(email: string, password: string): Observable<QuotationSettings> {
    return this.withCsrf((options) =>
      this.http.post(`${this.origin}/api/v1/login`, { email, password }, options),
    ).pipe(switchMap(() => this.load()));
  }

  signOut(): Observable<void> {
    return this.withCsrf((options) => this.http.post<void>(`${this.origin}/api/v1/logout`, {}, options));
  }

  private withCsrf<T>(
    request: (options: { withCredentials: boolean; headers: Record<string, string> }) => Observable<T>,
  ): Observable<T> {
    return this.http.get<void>(`${this.origin}/sanctum/csrf-cookie`, this.credentials).pipe(
      switchMap(() => {
        const cookie = this.document.cookie.split(';').map((entry) => entry.trim())
          .find((entry) => entry.startsWith('XSRF-TOKEN='));
        if (!cookie) return throwError(() => new HttpErrorResponse({ status: 419 }));

        return request({
          ...this.credentials,
          headers: { ...this.credentials.headers, 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) },
        });
      }),
    );
  }
}
