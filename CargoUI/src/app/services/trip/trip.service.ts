import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';
import {
  Trip,
  TripAnalysis,
  TripAnalysisDraft,
  TripConfirmPayload,
  TripCosts,
  TripHistoryEntry,
  TripPayload,
} from '../../models/trip/trip.model';
import { TripTicket } from '../../models/trip/trip-ticket.model';

@Injectable({ providedIn: 'root' })
export class TripService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<Trip[]>> {
    return this.api.envelope<Trip[]>('trips', query);
  }

  find(id: string): Observable<Trip> {
    return this.api.get<Trip>(`trips/${id}`);
  }

  categories(): Observable<string[]> {
    return this.api.get<string[]>('trip-categories');
  }

  categoryCatalog(): Observable<{ name: string; archived: boolean }[]> {
    return this.api.get<{ name: string; archived: boolean }[]>('trip-categories/catalog');
  }

  setCategoryArchived(name: string, archived: boolean): Observable<{ name: string; archived: boolean }> {
    return this.api.patch<{ name: string; archived: boolean }>('trip-categories/archive', { name, archived });
  }

  addCategory(name: string): Observable<{ name: string }> {
    return this.api.post<{ name: string }>('trip-categories', { name });
  }

  ticket(id: string): Observable<TripTicket> {
    return this.api.get<TripTicket>(`trips/${id}/ticket`);
  }

  ticketPdf(id: string): Observable<Blob> {
    return this.api.blob(`trips/${id}/ticket.pdf`);
  }

  emailPrintedTicket(id: string, printId: string): Observable<{ status: 'queued' | 'no_recipient' | 'mail_unavailable' }> {
    return this.api.post(`trips/${id}/ticket/print`, { print_id: printId });
  }

  history(id: string): Observable<TripHistoryEntry[]> {
    return this.api.get<TripHistoryEntry[]>(`trips/${id}/history`);
  }

  costs(id: string): Observable<TripCosts> {
    return this.api.get<TripCosts>(`trips/${id}/costs`);
  }

  create(payload: TripPayload): Observable<Trip> {
    return this.api.post<Trip>('trips', payload);
  }

  analyze(draft: TripAnalysisDraft, includeAi = true): Observable<TripAnalysis> {
    return this.api.post<TripAnalysis>('trips/analyze', { ...draft, include_ai: includeAi });
  }

  update(id: string, payload: Partial<TripPayload>): Observable<Trip> {
    return this.api.patch<Trip>(`trips/${id}`, payload);
  }

  updateDeliveryStores(id: string, storeIds: string[]): Observable<Trip> {
    return this.api.patch<Trip>(`trips/${id}/delivery-stores`, { store_ids: storeIds });
  }

  updateCrewSalaries(id: string, salaries: Pick<TripPayload, 'driver_salary_cents' | 'helper_salary_cents'>): Observable<Trip> {
    return this.api.patch<Trip>(`trips/${id}/crew-salaries`, salaries);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`trips/${id}`);
  }

  confirm(id: string, payload: TripConfirmPayload): Observable<Trip> {
    return this.api.post<Trip>(`trips/${id}/confirm`, payload);
  }

  dispatch(id: string, location: string): Observable<Trip> {
    return this.api.post<Trip>(`trips/${id}/dispatch`, { location });
  }

  complete(id: string, receiver: string): Observable<Trip> {
    return this.api.post<Trip>(`trips/${id}/complete`, { receiver_name: receiver });
  }
}
