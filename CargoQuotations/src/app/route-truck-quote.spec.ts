import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, input, output } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { RoutePoint } from '../../../shared/quotations/road-route';
import { App } from './app';
import { Builder } from './builder';
import { QuoteStore } from './quote-store';
import { QuotationSettingsApi } from './quotation-settings-api';
import { RouteMap, RouteMapPin } from './route-map';
import { NamedRoutePoint, RoutePricing } from './route-pricing';
import { RouteTruckQuote } from './route-truck-quote';
import { SavedQuotes } from './saved-quotes';

@Component({ selector: 'app-trucking-route-map', template: '' })
class RouteMapStub {
  readonly pins = input.required<RouteMapPin[]>();
  readonly path = input.required<RoutePoint[]>();
  readonly activeLabel = input.required<string>();
  readonly activeId = input.required<number>();
  readonly picked = output<NamedRoutePoint>();
}

it('opens mapped trucking inside New quotation and saves the ordered route and price', async () => {
  const origin = { place: 'Cargorush Trucking Services', lat: 8.5, lng: 124.59 };
  const first = { place: 'East dock', lat: 8.45, lng: 124.63 };
  const last = { place: 'West warehouse', lat: 8.23, lng: 124.24 };
  const measure = vi.fn(async (stops: NamedRoutePoint[]) => ({ metres: 15250, path: stops, source: 'truck' }));
  const options = {
    origin, max_drop_offs: 11, truck_routing_available: true,
    truck_sizes: [{ id: 'small', name: 'Small Truck', cbm: 17, quotation_per_km_cents: 5000 }],
  };
  const updated = { ...options, truck_sizes: [{ ...options.truck_sizes[0], quotation_per_km_cents: 6000 }] };
  const save = vi.fn(() => of(updated));
  TestBed.configureTestingModule({ providers: [
    provideHttpClient(), provideHttpClientTesting(),
    provideRouter([
      { path: 'quotations', component: Builder },
      { path: 'saved', component: SavedQuotes },
      { path: '', component: App },
    ]),
    { provide: RoutePricing, useValue: {
      getOptions: async () => options,
      measure,
    } },
    { provide: QuotationSettingsApi, useValue: { load: () => of(options), save } },
  ] }).overrideComponent(RouteTruckQuote, { remove: { imports: [RouteMap] }, add: { imports: [RouteMapStub] } });

  const harness = await RouterTestingHarness.create('/quotations');
  const page = harness.routeNativeElement!;
  const button = (label: string) => [...page.querySelectorAll('button')].find((option) => option.textContent?.trim() === label)!;
  expect(page.textContent).toContain('Choose a published route');
  button('Trucking').click();
  await harness.fixture.whenStable();
  const map = harness.routeDebugElement!.query(By.directive(RouteMapStub)).componentInstance as RouteMapStub;
  expect(map.pins()[0].point).toEqual(origin);
  map.picked.emit(last);
  button('Add drop-off').click();
  await harness.fixture.whenStable();
  map.picked.emit(first);
  page.querySelector<HTMLButtonElement>('[aria-label="Move drop-off 2 up"]')!.click();
  await harness.fixture.whenStable();
  button('Calculate quotation').click();
  await harness.fixture.whenStable();

  expect(measure).toHaveBeenCalledExactlyOnceWith([origin, first, last], true);
  expect(page.textContent).toContain('15.25 km × ₱50.00/km');
  expect(page.textContent).toContain('₱762.50');
  expect(page.textContent).toContain('OpenRouteService truck routing');
  expect(button('Download PDF')).toBeTruthy();
  button('Save quotation').click();
  await harness.fixture.whenStable();
  const store = TestBed.inject(QuoteStore);
  const saved = store.saved()[0];
  expect(saved.estimate.routeStops).toEqual(['East dock', 'West warehouse']);
  expect(saved.estimate.total).toBe(762.5);

  const dialog = page.querySelector('dialog')!;
  dialog.showModal = vi.fn(() => { dialog.open = true; });
  button('Rate settings').click();
  await harness.fixture.whenStable();
  expect(dialog.open).toBe(true);
  const price = dialog.querySelector<HTMLInputElement>('input[name="small"]')!;
  price.value = '60';
  price.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  button('Save rates').click();
  await harness.fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith([{ id: 'small', quotation_per_km_cents: 6000 }]);
  expect(page.textContent).toContain('₱915.00');
  expect(map.pins().map((pin) => pin.point)).toEqual([origin, first, last]);
  expect(measure).toHaveBeenCalledTimes(1);
  expect(store.saved()[0].estimate.total).toBe(762.5);

  const savedPage = await harness.navigateByUrl('/saved', SavedQuotes);
  expect(savedPage).toBeTruthy();
  expect(harness.routeNativeElement!.querySelector('.print-sheet')?.textContent).toContain('East dock');
  const download = harness.routeNativeElement!.querySelector<HTMLButtonElement>('app-quotation-pdf-button button')!;
  download.click();
  const request = TestBed.inject(HttpTestingController).expectOne((req) => req.url.endsWith('/api/v1/quotations/document.pdf'));
  expect(request.request.body).toMatchObject({
    saved_id: saved.id, dropoffs: ['East dock', 'West warehouse'], route_metres: 15250,
    route_pins: [origin, first, last].map(({ lat, lng }) => ({ lat, lng })),
    lines: [{ label: 'Road distance charge', cents: 76250 }],
  });
  request.flush(new Blob(), { status: 503, statusText: 'Service unavailable' });
  await harness.fixture.whenStable();
  expect(harness.routeNativeElement!.textContent).toContain('Could not download the quotation PDF');
  await harness.navigateByUrl('/quotations?service=l300');
  expect(harness.routeNativeElement!.textContent).toContain('Choose a published route');
  expect(harness.routeNativeElement!.querySelector('app-route-truck-quote')).toBeNull();
  store.remove(saved.id);
});
