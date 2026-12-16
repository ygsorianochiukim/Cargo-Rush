import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { GeoService } from '../services/geo/geo.service';
import { GoogleMapsService } from '../services/geo/google-maps.service';
import { MapPicker } from './map-picker';

it('sets a pin on Google Maps and emits its updated coordinates when dragged', async () => {
  type MapEvent = { latLng: { toJSON: () => google.maps.LatLngLiteral } };
  const click = vi.fn((_name: string, _callback: (event: MapEvent) => void) => ({ remove: vi.fn() }));
  const pinOptions = vi.fn();
  const reverse = vi.fn((lat: number, lng: number) => of({ lat, lng, place: 'Yard' }));
  const markers: Marker[] = [];
  class Marker extends EventTarget {
    position?: google.maps.LatLngLiteral;

    constructor(options: google.maps.marker.AdvancedMarkerElementOptions) {
      super();
      pinOptions(options);
      markers.push(this);
    }
  }
  TestBed.configureTestingModule({ providers: [
    { provide: GeoService, useValue: { reverse } },
    {
      provide: GoogleMapsService,
      useValue: {
        authenticationFailed: signal(false),
        load: async () => ({
          Map: class {
            addListener = click;
            unbindAll = vi.fn();
          },
          AdvancedMarkerElement: Marker,
          mapId: 'test-map',
        }),
      },
    },
  ] });
  const fixture = TestBed.createComponent(MapPicker);
  const changed = vi.fn();
  fixture.componentInstance.changed.subscribe(changed);
  fixture.detectChanges();
  await fixture.whenStable();

  const selected = { lat: 8.48, lng: 124.58 };
  expect(click.mock.calls[0][0]).toBe('click');
  click.mock.calls[0][1]({ latLng: { toJSON: () => selected } });
  expect(pinOptions).toHaveBeenCalledWith(expect.objectContaining({ position: selected, gmpDraggable: true }));
  expect(changed).toHaveBeenLastCalledWith({ ...selected, place: 'Yard' });

  const moved = { lat: 8.49, lng: 124.59 };
  markers[0].position = moved;
  markers[0].dispatchEvent(new Event('gmp-dragend'));
  expect(changed).toHaveBeenLastCalledWith({ ...moved, place: 'Yard' });
  expect(reverse).toHaveBeenCalledOnce();
});

it('finds a business with Google Places and pins the selected result', async () => {
  const position = { lat: 8.49, lng: 124.58 };
  const fetchFields = vi.fn().mockResolvedValue(undefined);
  const search = vi.fn().mockResolvedValue({
    suggestions: [{
      placePrediction: {
        placeId: 'garage',
        mainText: { text: 'Cargorush Trucking Services Garage' },
        secondaryText: { text: 'Cagayan de Oro, Philippines' },
        toPlace: () => ({ fetchFields, location: { toJSON: () => position } }),
      },
    }],
  });
  const center = vi.fn();
  TestBed.configureTestingModule({ providers: [
    { provide: GeoService, useValue: { search: vi.fn() } },
    {
      provide: GoogleMapsService,
      useValue: {
        authenticationFailed: signal(false),
        load: async () => ({
          Map: class {
            addListener = () => ({ remove: vi.fn() });
            unbindAll = vi.fn();
            getBounds = () => undefined;
            setCenter = center;
            setZoom = vi.fn();
          },
          AdvancedMarkerElement: EventTarget,
          mapId: 'test-map',
        }),
        loadPlaces: async () => ({
          AutocompleteSessionToken: class {},
          AutocompleteSuggestion: { fetchAutocompleteSuggestions: search },
        }),
      },
    },
  ] });
  const fixture = TestBed.createComponent(MapPicker);
  const changed = vi.fn();
  fixture.componentInstance.changed.subscribe(changed);
  fixture.detectChanges();
  await fixture.whenStable();

  const input = fixture.nativeElement.querySelector('input[type="search"]') as HTMLInputElement;
  input.value = 'cargorush';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  await vi.waitFor(() => expect(search).toHaveBeenCalledWith(expect.objectContaining({
    input: 'cargorush', includedRegionCodes: ['ph'], sessionToken: expect.any(Object),
  })));
  await fixture.whenStable();
  expect(fixture.nativeElement.textContent).toContain('Cargorush Trucking Services Garage');

  input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
  await fixture.whenStable();
  expect(fetchFields).toHaveBeenCalledWith({ fields: ['location'] });
  expect(center).toHaveBeenCalledWith(position);
  expect(changed).toHaveBeenLastCalledWith({ ...position, place: 'Cargorush Trucking Services Garage' });
});
