import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { CrewOption, Driver, DriverPayload } from '../../models/driver/driver.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

@Injectable({ providedIn: 'root' })
export class DriverService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<Driver[]>> {
    return this.api.envelope<Driver[]>('drivers', query);
  }

  options(query: ListQuery): Observable<Envelope<CrewOption[]>> {
    return this.api.envelope<CrewOption[]>('driver-options', query);
  }

  helpers(query?: ListQuery): Observable<Envelope<Driver[]>> {
    return this.api.envelope<Driver[]>('drivers', { per_page: 100, ...query, role: 'helper' });
  }

  crew(query?: ListQuery): Observable<Envelope<CrewOption[]>> {
    return this.options({ per_page: 100, ...query, role: 'all' });
  }

  find(id: string): Observable<Driver> {
    return this.api.get<Driver>(`drivers/${id}`);
  }

  create(payload: DriverPayload): Observable<Driver> {
    return this.api.post<Driver>('drivers', payload);
  }

  update(id: string, payload: Partial<DriverPayload>): Observable<Driver> {
    return this.api.patch<Driver>(`drivers/${id}`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`drivers/${id}`);
  }

  setAvailability(id: string, available: boolean): Observable<Driver> {
    return this.api.post<Driver>(`drivers/${id}/availability`, { available });
  }
}
