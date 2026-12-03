import { ChangeDetectionStrategy, Component, inject } from '@angular/core';

import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { DeliveryStore, DeliveryStoreService } from '../../services/trip/delivery-store.service';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { ListToolbar } from '../../shared/list-toolbar';
import { RecordSpec, statusOptions } from '../../shared/record-form-spec';
import { recordList } from '../../shared/record-list';
import { ErrorState } from '../../shared/states';

@Component({
  selector: 'app-stores',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DataTable, ErrorState, ListToolbar],
  template: `
    @if (canManage()) {
      <app-list-toolbar
        [count]="list.rows()?.length ?? null"
        singular="store"
        plural="stores"
        actionLabel="New store"
        (add)="list.create()"
      />
    }

    <app-card [padded]="false">
      @if (list.error(); as message) {
        <app-error-state [message]="message" (retry)="list.refresh()" />
      } @else {
        <app-data-table
          [columns]="columns"
          [rows]="list.rows()"
          [minWidth]="560"
          [rowAction]="canManage() ? 'Edit store' : null"
          [rowLabel]="label"
          emptyIcon="map-pin"
          emptyTitle="No stores yet"
          emptyBody="Add delivery locations to select when planning trips."
          (open)="list.edit($event)"
        />
      }
    </app-card>
  `,
})
export class StoresPage {
  private readonly stores = inject(DeliveryStoreService);
  private readonly identity = inject(IdentityService);

  protected readonly canManage = () => this.identity.can('trips.manage');
  protected readonly label = (store: DeliveryStore) => store.name || store.store_number || store.address || 'Store';

  private readonly spec: RecordSpec<DeliveryStore> = {
    noun: 'store',
    icon: 'map-pin',
    title: this.label,
    fields: [
      { key: 'store_number', label: 'Store number', kind: 'text', required: true, digitsOnly: true },
      { key: 'name', label: 'Store name', kind: 'text' },
      { key: 'contact', label: 'Contact', kind: 'text' },
      { key: 'latitude', label: 'Latitude', kind: 'number', min: -90, max: 90, step: 'any', blank: null },
      { key: 'longitude', label: 'Longitude', kind: 'number', min: -180, max: 180, step: 'any', blank: null },
      {
        key: 'status',
        label: 'Status',
        kind: 'select',
        options: statusOptions(['active', 'inactive']),
        blank: 'active',
        required: true,
        hint: 'Only active stores can be added to new stops.',
      },
    ],
    toForm: ({ name, store_number, contact, status, latitude, longitude }) => ({ name, store_number, contact, status, latitude, longitude }),
    toPayload: (values) => values,
    save: (values, id) => this.stores.save(values, id),
  };

  protected readonly list = recordList(this.spec, () => allPages((query) => this.stores.list(query)));
  protected readonly columns: Column<DeliveryStore>[] = [
    { label: 'Store number', kind: 'strong', value: (store) => store.store_number },
    { label: 'Store name', value: (store) => store.name },
    { label: 'Contact', value: (store) => store.contact },
    { label: 'Status', kind: 'status', status: (store) => store.status },
  ];
}
