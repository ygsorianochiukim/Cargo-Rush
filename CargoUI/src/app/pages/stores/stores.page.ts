import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';

import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { DeliveryStore, DeliveryStoreService } from '../../services/trip/delivery-store.service';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { Icon } from '../../shared/icon';
import { ListToolbar } from '../../shared/list-toolbar';
import { Modal } from '../../shared/modal';
import { RecordSpec, statusOptions } from '../../shared/record-form-spec';
import { recordList } from '../../shared/record-list';
import { ErrorState } from '../../shared/states';
import { StoreMap } from './store-map';

@Component({
  selector: 'app-stores',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DataTable, ErrorState, Icon, ListToolbar, Modal, StoreMap],
  template: `
    <app-list-toolbar
      [count]="list.rows()?.length ?? null"
      singular="store"
      plural="stores"
      actionLabel="New store"
      [showAdd]="canManage()"
      (add)="list.create()">
      <button list-action type="button" (click)="mapOpen.set(true)" [disabled]="list.rows() === null"
        class="inline-flex h-10 items-center gap-2 rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50">
        <app-icon name="map-pin" [size]="16" />
        Store map
      </button>
    </app-list-toolbar>

    @if (mapOpen()) {
      <app-modal [(open)]="mapOpen" title="Store map" icon="map-pin" size="lg">
        @defer (when mapOpen()) {
          <app-store-map [stores]="list.rows() ?? []" />
        } @placeholder {
          <p role="status" class="my-8 text-center text-[13px] text-cr-ink-muted">Loading map…</p>
        } @error {
          <p role="alert" class="my-8 text-center text-[13px] text-cr-red">Could not load the map. Close and reopen it to retry.</p>
        }
      </app-modal>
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

  protected readonly mapOpen = signal(false);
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
      { key: 'latitude', label: 'Latitude', kind: 'number', blank: null, min: -90, max: 90, step: 'any' },
      { key: 'longitude', label: 'Longitude', kind: 'number', blank: null, min: -180, max: 180, step: 'any' },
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
    toForm: ({ name, store_number, contact, status, latitude, longitude }) => ({
      name, store_number, contact, status, latitude, longitude,
    }),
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
