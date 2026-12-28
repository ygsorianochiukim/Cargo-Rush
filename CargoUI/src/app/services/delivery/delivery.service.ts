import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { DeliveryFuelEntry, DeliveryFuelPayload, DeliveryLog, DeliveryReport } from '../../models/delivery/delivery.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

@Injectable({ providedIn: 'root' })
export class DeliveryService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<DeliveryLog[]>> {
    return this.api.envelope<DeliveryLog[]>('delivery-logs', query);
  }

  find(id: string): Observable<DeliveryLog> {
    return this.api.get<DeliveryLog>(`delivery-logs/${id}`);
  }

  fuelHistory(id: string): Observable<DeliveryFuelEntry[]> {
    return this.api.get<DeliveryFuelEntry[]>(`delivery-logs/${id}/fuel-entries`);
  }

  saveFuelEntry(id: string, payload: DeliveryFuelPayload, entry: DeliveryFuelEntry | null): Observable<DeliveryLog> {
    const path = `delivery-logs/${id}/fuel-entries`;
    return entry === null
      ? this.api.post<DeliveryLog>(path, payload)
      : this.api.patch<DeliveryLog>(`${path}/${entry.id ?? 'legacy'}`, payload);
  }

  saveDispatchSlip(id: string, number: string | null): Observable<DeliveryLog> {
    return this.api.patch<DeliveryLog>(`delivery-logs/${id}/dispatch-slip`, { dispatch_slip_number: number });
  }

  saveDrops(id: string, count: number | null): Observable<DeliveryLog> {
    return this.api.patch<DeliveryLog>(`delivery-logs/${id}/drops`, { drop_count: count });
  }

  saveDemurrage(id: string, minutes: number | null): Observable<DeliveryLog> {
    return this.api.patch<DeliveryLog>(`delivery-logs/${id}/demurrage`, { demurrage_minutes: minutes });
  }

  saveToll(id: string, cents: number | null, receipt: string | null): Observable<DeliveryLog> {
    return this.api.patch<DeliveryLog>(`delivery-logs/${id}/toll`, {
      toll_cents: cents, toll_receipt_no: receipt,
    });
  }

  recordOdometer(id: string, reading: number | null): Observable<DeliveryLog> {
    return this.api.patch<DeliveryLog>(`delivery-logs/${id}/odometer`, { end_odometer_km: reading });
  }

  report(): Observable<DeliveryReport> {
    return this.api.get<DeliveryReport>('delivery-logs/report');
  }
}
