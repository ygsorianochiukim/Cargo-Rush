import { DOCUMENT } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable, switchMap, throwError } from 'rxjs';
import { portalApiOrigin } from './portal-api-origin';
import { RouteOptions, TruckRate } from './route-pricing';

export interface TruckRateChange {
  id: string;
  quotation_per_km_cents: number | null;
}

export interface QuotationSettings extends Omit<RouteOptions, 'truck_sizes'> {
  truck_sizes: (Omit<TruckRate, 'quotation_per_km_cents'> & TruckRateChange)[];
}

@Injectable({ providedIn: 'root' })
export class QuotationSettingsApi {
  private readonly http = inject(HttpClient);
  private readonly document = inject(DOCUMENT);
  private readonly origin = portalApiOrigin(this.document);
  private readonly settingsUrl = `${this.origin}/api/v1/quotations/settings`;
  private readonly credentials = { withCredentials: true, headers: { Accept: 'application/json' } } as const;

  load(): Observable<QuotationSettings> {
    return this.http.get<{ data: QuotationSettings }>(this.settingsUrl, this.credentials).pipe(map(({ data }) => data));
  }

  save(rates: TruckRateChange[]): Observable<QuotationSettings> {
    return this.withCsrf((options) =>
      this.http.put<{ data: QuotationSettings }>(this.settingsUrl, { rates }, options),
    ).pipe(map(({ data }) => data));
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
