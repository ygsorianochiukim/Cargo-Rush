import { HttpResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';

import { ApiService } from '../shared/api.service';
import {
  BracketPayload,
  CustomerFuelPreference,
  CustomerFuelPreferenceResult,
  CustomerRate,
  CustomerRateCard,
  CustomerRateCopyResult,
  CustomerRatePayload,
  DieselPrice,
  DieselPricePayload,
  DieselState,
  PricingCustomer,
  PricingBracket,
  PricingZone,
  PricingZonePayload,
  QuoteBreakdown,
  QuoteRequest,
  QuoteRoute,
  QuoteRoutePins,
  QuoteSettings,
  TruckCategory,
  TruckCategoryPayload,
  TruckSize,
  TruckSizePayload,
} from '../../models/pricing/pricing.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

@Injectable({ providedIn: 'root' })
export class PricingService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<PricingZone[]>> {
    return this.api.envelope<PricingZone[]>('pricing/zones', query);
  }

  customerOptions(query?: ListQuery): Observable<Envelope<PricingCustomer[]>> {
    return this.api.envelope<PricingCustomer[]>('pricing/customers', query);
  }

  customerRates(customerId: string): Observable<CustomerRateCard> {
    return this.api.get<CustomerRateCard>(`pricing/customers/${customerId}/rates`);
  }

  downloadCdiRateCard(customerId: string, cardId?: string): Observable<HttpResponse<Blob>> {
    const query = cardId ? '?card_id=' + encodeURIComponent(cardId) : '';
    return this.api.blobResponse(`pricing/customers/${customerId}/rates/rate-card.pdf${query}`);
  }

  saveDemurrageFee(customerId: string, cents: number | null): Observable<{ demurrage_hourly_cents: number | null }> {
    return this.api.put<{ demurrage_hourly_cents: number | null }>(`pricing/customers/${customerId}/demurrage-fee`, { demurrage_hourly_cents: cents });
  }

  saveCustomerFuelPreference(customerId: string, preference: CustomerFuelPreference): Observable<CustomerFuelPreferenceResult> {
    return this.api.put<CustomerFuelPreferenceResult>(`pricing/customers/${customerId}/fuel-preference`, preference);
  }

  createCustomerRateCard(customerId: string, name: string): Observable<{ id: string; name: string }> {
    return this.api.post<{ id: string; name: string }>(`pricing/customers/${customerId}/rates/cards`, { name });
  }

  saveCustomerRate(customerId: string, payload: CustomerRatePayload, rateId?: string): Observable<CustomerRate> {
    const path = `pricing/customers/${customerId}/rates`;
    return rateId ? this.api.put<CustomerRate>(`${path}/${rateId}`, payload) : this.api.post<CustomerRate>(path, payload);
  }

  removeCustomerRate(customerId: string, rateId: string): Observable<void> {
    return this.api.delete(`pricing/customers/${customerId}/rates/${rateId}`);
  }

  copyCustomerBands(customerId: string): Observable<CustomerRateCopyResult> {
    return this.api.post<CustomerRateCopyResult>(`pricing/customers/${customerId}/rates/copy-bands`, {});
  }

  copyDefaultCdiBands(customerId: string, cardId: string): Observable<{ added: number }> {
    return this.api.post<{ added: number }>(`pricing/customers/${customerId}/rates/cards/${cardId}/copy-default-bands`, {});
  }

  initializeCdiCard(customerId: string): Observable<{ added: number }> {
    return this.api.post<{ added: number }>(`pricing/customers/${customerId}/rates/initialize-cdi-card`, {});
  }

  publishCustomerDraft(customerId: string, rateId: string): Observable<void> {
    return this.api.postVoid(`pricing/customers/${customerId}/rates/${rateId}/publish`);
  }

  create(payload: PricingZonePayload): Observable<PricingZone> {
    return this.api.post<PricingZone>('pricing/zones', payload);
  }

  update(id: string, payload: Partial<PricingZonePayload>): Observable<PricingZone> {
    return this.api.patch<PricingZone>(`pricing/zones/${id}`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`pricing/zones/${id}`);
  }

  diesel(): Observable<DieselState> {
    return this.api.get<DieselState>('pricing/diesel');
  }

  recordDiesel(payload: DieselPricePayload): Observable<DieselPrice> {
    return this.api.post<DieselPrice>('pricing/diesel', payload);
  }

  quote(request: QuoteRequest): Observable<QuoteBreakdown> {
    return this.api.post<QuoteBreakdown>('pricing/quote', request);
  }

  quoteRoute(pins: QuoteRoutePins): Observable<QuoteRoute> {
    return this.api.post<QuoteRoute>('pricing/quote-route', pins);
  }

  quoteSettings(): Observable<QuoteSettings> {
    return this.api.get<QuoteSettings>('pricing/quote-settings');
  }

  saveQuoteSettings(settings: QuoteSettings): Observable<QuoteSettings> {
    return this.api.put<QuoteSettings>('pricing/quote-settings', settings);
  }
}

@Injectable({ providedIn: 'root' })
export class RateCardService {
  private readonly api = inject(ApiService);

  card(): Observable<Envelope<PricingBracket[]>> {
    return this.api.envelope<PricingBracket[]>('pricing/card');
  }

  saveCard(brackets: BracketPayload[]): Observable<Envelope<PricingBracket[]>> {
    return this.api.putEnvelope<PricingBracket[]>('pricing/card', { brackets });
  }

  truckCategories(activeOnly = false): Observable<Envelope<TruckCategory[]>> {
    return this.api.envelope<TruckCategory[]>(
      'pricing/truck-categories',
      activeOnly ? { active: 1 } : undefined,
    );
  }

  createCategory(payload: TruckCategoryPayload): Observable<TruckCategory> {
    return this.api.post<TruckCategory>('pricing/truck-categories', payload);
  }

  updateCategory(id: string, payload: Partial<TruckCategoryPayload>): Observable<TruckCategory> {
    return this.api.patch<TruckCategory>(`pricing/truck-categories/${id}`, payload);
  }

  removeCategory(id: string): Observable<{ retired: TruckCategory | null; reason: string | null }> {
    return this.api.deleteEnvelope<TruckCategory>(`pricing/truck-categories/${id}`).pipe(
      map((envelope) => ({
        retired: envelope?.data ?? null,
        reason: (envelope?.meta?.['reason'] as string | undefined) ?? null,
      })),
    );
  }

  truckSizes(activeOnly = false): Observable<Envelope<TruckSize[]>> {
    return this.api.envelope<TruckSize[]>('pricing/truck-sizes', activeOnly ? { active: 1 } : undefined);
  }

  createSize(payload: TruckSizePayload): Observable<TruckSize> {
    return this.api.post<TruckSize>('pricing/truck-sizes', payload);
  }

  updateSize(id: string, payload: Partial<TruckSizePayload>): Observable<TruckSize> {
    return this.api.patch<TruckSize>(`pricing/truck-sizes/${id}`, payload);
  }

  removeSize(id: string): Observable<{ retired: TruckSize | null; reason: string | null }> {
    return this.api.deleteEnvelope<TruckSize>(`pricing/truck-sizes/${id}`).pipe(
      map((envelope) => ({
        retired: envelope?.data ?? null,
        reason: (envelope?.meta?.['reason'] as string | undefined) ?? null,
      })),
    );
  }
}
