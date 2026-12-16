import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { expect, it, vi } from 'vitest';

import { GoogleMapsService } from '../../services/geo/google-maps.service';
import { DeliveryStore } from '../../services/trip/delivery-store.service';
import { StoreMap } from './store-map';

it('shows stores with saved coordinates and lists colocated stores on their shared Google Maps pin', async () => {
  const markers: EventTarget[] = [];
  const fitBounds = vi.fn();
  const setContent = vi.fn();
  const open = vi.fn();
  class Marker extends EventTarget {
    constructor() {
      super();
      markers.push(this);
    }
  }
  TestBed.configureTestingModule({ providers: [{
    provide: GoogleMapsService,
    useValue: {
      authenticationFailed: signal(false),
      load: async () => ({
        Map: class {
          fitBounds = fitBounds;
          addListener = () => ({ remove: vi.fn() });
          unbindAll = vi.fn();
        },
        InfoWindow: class {
          setContent = setContent;
          open = open;
          close = vi.fn();
        },
        LatLngBounds: class { extend = vi.fn(); },
        AdvancedMarkerElement: Marker,
        mapId: 'test-map',
      }),
    },
  }] });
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
  await fixture.whenStable();

  const view = fixture.nativeElement as HTMLElement;
  expect(view.querySelector('[role="status"]')?.textContent).toContain('3 of 4 stores pinned');
  expect(fitBounds).toHaveBeenCalledOnce();
  expect(markers).toHaveLength(2);
  markers[0].dispatchEvent(new Event('gmp-click'));
  expect(open).toHaveBeenCalledWith(expect.objectContaining({ anchor: markers[0] }));
  const items = setContent.mock.calls[0][0].querySelectorAll('li') as NodeListOf<HTMLLIElement>;
  expect(Array.from(items, (item) => item.textContent)).toEqual(['0042 · North', '0043 · North Annex']);
});
