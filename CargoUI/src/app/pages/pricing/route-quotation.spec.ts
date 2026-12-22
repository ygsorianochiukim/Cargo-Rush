import { Component, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { Coordinates } from '../../models/geo/geo.model';
import { QuoteRoutePins } from '../../models/pricing/pricing.model';
import { GoogleMapsService } from '../../services/geo/google-maps.service';
import { RouteQuotationService } from '../../services/pricing/route-quotation.service';
import { ApiService } from '../../services/shared/api.service';
import { LocationField } from '../../shared/location-field';
import { QuoteRouteMap } from './quote-route-map';
import { RouteQuotation } from './route-quotation';

@Component({ selector: 'app-quote-route-map', template: '' })
class RouteMapStub {
  readonly pins = input.required<QuoteRoutePins>();
  readonly path = input.required<Coordinates[]>();
  readonly dropOffs = input.required<Coordinates[]>();
}

it('quotes all pinned drops in order using the selected truck size and clears a changed route', async () => {
  const origin = { place: 'Cargorush Trucking Services', lat: 8.50, lng: 124.59 };
  const dock = { place: 'Dock', lat: 8.45, lng: 124.63 };
  const warehouse = { place: 'Warehouse', lat: 8.23, lng: 124.24 };
  const measure = vi.fn(async (stops: Coordinates[]) => ({ metres: 15250, path: stops, source: 'truck' }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: RouteQuotationService, useValue: {
      options: () => of({
        origin, max_drop_offs: 11, truck_routing_available: true,
        truck_sizes: [
          { id: 'small', name: 'Small Truck', quotation_per_km_cents: 3000 },
          { id: 'large', name: '10 Wheeler', quotation_per_km_cents: 6500,
            quotation_distance_tier: { included_metres: 20_000, base_cents: 150_000 },
            quotation_weight_tier: { included_grams: 5000, base_cents: 150_000, per_kg_cents: 6000 } },
          { id: 'unpriced', name: 'Unpriced truck', quotation_per_km_cents: null },
        ],
      }),
      measure,
    } },
  ] }).overrideComponent(RouteQuotation, { remove: { imports: [QuoteRouteMap] }, add: { imports: [RouteMapStub] } });

  const fixture = TestBed.createComponent(RouteQuotation);
  await fixture.whenStable();
  const page: HTMLElement = fixture.nativeElement;
  const fields = () => fixture.debugElement.queryAll(By.directive(LocationField))
    .map((field) => field.componentInstance as LocationField);
  expect(fields()[0].value()).toEqual(origin);

  const add = [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Add drop-off'))!;
  add.click();
  await fixture.whenStable();
  fields()[1].changed.emit(warehouse);
  fields()[2].changed.emit(dock);
  page.querySelector<HTMLButtonElement>('button[aria-label="Move drop-off 2 up"]')!.click();
  await fixture.whenStable();

  const truck = page.querySelector('select')!;
  expect(truck.querySelector('option[value="unpriced"]')).toBeNull();
  truck.value = 'small';
  truck.dispatchEvent(new Event('change'));
  page.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
  await fixture.whenStable();

  expect(measure).toHaveBeenCalledExactlyOnceWith([
    { lat: origin.lat, lng: origin.lng }, { lat: dock.lat, lng: dock.lng }, { lat: warehouse.lat, lng: warehouse.lng },
  ], true);
  expect(page.textContent).toContain('15.25 km');
  expect(page.textContent).toContain('457.50');

  truck.value = 'large';
  truck.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(page.textContent).not.toContain('Route quote total');
  const weight = page.querySelector<HTMLInputElement>('[name="cargo-weight"]')!;
  weight.value = '5';
  weight.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.textContent).not.toContain('distance charge');
  expect(page.textContent).toContain('First 5 kg');
  expect(page.textContent).not.toContain('Excess');
  const total = page.querySelector('.bg-cr-tint dd')!;
  expect(total.textContent).toContain('1,500.00');
  expect(measure).toHaveBeenCalledTimes(1);

  const companyStart = page.querySelector<HTMLInputElement>('[name="company-start"]')!;
  expect(companyStart.checked).toBe(true);
  companyStart.click();
  await fixture.whenStable();
  expect(fields()[0].value().lat).toBeNull();
  expect(page.textContent).not.toContain('Route quote total');
  const pickup = { place: 'Customer pickup', lat: 8.42, lng: 124.62 };
  fields()[0].changed.emit(pickup);
  page.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
  await fixture.whenStable();
  expect(measure).toHaveBeenLastCalledWith([
    { lat: pickup.lat, lng: pickup.lng }, { lat: dock.lat, lng: dock.lng }, { lat: warehouse.lat, lng: warehouse.lng },
  ], true);
  companyStart.click();
  await fixture.whenStable();
  expect(fields()[0].value()).toEqual(origin);
  companyStart.click();
  await fixture.whenStable();
  expect(fields()[0].value()).toEqual(pickup);

  page.querySelector<HTMLButtonElement>('button[aria-label="Remove drop-off 1"]')!.click();
  await fixture.whenStable();
  expect(page.textContent).not.toContain('Route quote total');
  expect(fields()[1].value()).toEqual(warehouse);
});

it('requests the ordered Google Maps driving route when truck routing is unavailable', async () => {
  const stops = [
    { lat: 8.50, lng: 124.59 }, { lat: 8.45, lng: 124.63 },
    { lat: 8.23, lng: 124.24 }, { lat: 8.10, lng: 124.20 },
  ];
  const computeRoutes = vi.fn()
    .mockResolvedValueOnce({ routes: [{ distanceMeters: 123456, path: stops, legs: [20000, 40000, 63456].map((distanceMeters) => ({ distanceMeters })) }] })
    .mockResolvedValueOnce({ routes: [] });
  const post = vi.fn(() => of({ route: null }));
  TestBed.configureTestingModule({ providers: [
    { provide: ApiService, useValue: { post } },
    { provide: GoogleMapsService, useValue: { loadRoutes: async () => ({ Route: { computeRoutes } }) } },
  ] });
  const service = TestBed.inject(RouteQuotationService);

  await expect(service.measure(stops, true)).resolves.toEqual({ metres: 123456, legs: [20000, 40000, 63456], path: stops, source: 'driving' });
  expect(computeRoutes).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
    origin: stops[0],
    intermediates: [{ location: stops[1], vehicleStopover: true }, { location: stops[2], vehicleStopover: true }],
    destination: stops[3],
    fields: ['distanceMeters', 'path', 'legs'],
    travelMode: 'DRIVING',
  }));
  await expect(service.measure(stops, false)).rejects.toThrow('could not measure');
  expect(post).toHaveBeenCalledTimes(1);
});
