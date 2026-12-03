import { Injectable, inject } from '@angular/core';

import { ListQuery } from '../../models/shared/envelope.model';
import { ApiService } from '../shared/api.service';

export interface DeliveryStore {
  id: string;
  name: string | null;
  store_number: string | null;
  address: string | null;
  contact: string | null;
  latitude: number | null;
  longitude: number | null;
  status: 'active' | 'inactive';
}

@Injectable({ providedIn: 'root' })
export class DeliveryStoreService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery) {
    return this.api.envelope<DeliveryStore[]>('delivery-stores', query);
  }

  save(values: unknown, id?: string) {
    return id
      ? this.api.patch<DeliveryStore>(`delivery-stores/${id}`, values)
      : this.api.post<DeliveryStore>('delivery-stores', values);
  }
}
