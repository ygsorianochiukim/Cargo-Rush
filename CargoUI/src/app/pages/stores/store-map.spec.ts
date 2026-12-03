import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';

import { DeliveryStore } from '../../services/trip/delivery-store.service';
import { StoreMap } from './store-map';

it('shows stores with saved coordinates and lists colocated stores on their shared pin', () => {
  const fixture = TestBed.createComponent(StoreMap);
  const store = (id: string, name: string, latitude: number | null, longitude: number | null): DeliveryStore => ({
    id, name, latitude, longitude, store_number: id, address: null, contact: null, status: 'active',
  });
  fixture.componentRef.setInput('stores', [
    store('0042', 'North', 8.48, 124.58),
    store('0043', 'North Annex', 8.48, 124.58),
    store('0044', 'South', 8.41, 124.62),
    store('0045', 'Unpinned', null, null),
  ]);
  fixture.detectChanges();

  const view = fixture.nativeElement as HTMLElement;
  expect(view.querySelector('[role="status"]')?.textContent).toContain('3 of 4 stores pinned');
  const markers = view.querySelectorAll<HTMLElement>('.leaflet-marker-icon');
  expect(markers).toHaveLength(2);
  markers[0].click();
  const items = view.querySelectorAll('.leaflet-popup-content li');
  expect(Array.from(items, (item) => item.textContent)).toEqual(['0042 · North', '0043 · North Annex']);
});
