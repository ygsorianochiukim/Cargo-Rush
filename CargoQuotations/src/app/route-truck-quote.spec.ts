import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, input, output } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, onTestFinished, vi } from 'vitest';
import { blankQuote } from '../../../shared/quotations/estimate';
import { drivingRoadRoute, RoutePoint } from '../../../shared/quotations/road-route';
import { calculateRouteCharges } from '../../../shared/quotations/route-charges';
import { NewRouteVehicle, RouteRateChange } from '../../../shared/quotations/route-rate-settings';
import { App } from './app';
import { Builder } from './builder';
import { QuoteStore } from './quote-store';
import { QuotationSettingsApi } from './quotation-settings-api';
import { RouteMap, RouteMapPin } from './route-map';
import { NamedRoutePoint, RoutePricing } from './route-pricing';
import { RouteTruckQuote } from './route-truck-quote';
import { SavedQuotes } from './saved-quotes';
import { TruckingRateCards } from './trucking-rate-cards';

@Component({ selector: 'app-trucking-route-map', template: '' })
class RouteMapStub {
  readonly pins = input.required<RouteMapPin[]>();
  readonly path = input.required<RoutePoint[]>();
  readonly activeLabel = input.required<string>();
  readonly activeId = input.required<number>();
  readonly picked = output<NamedRoutePoint>();
}

it('shows one row per truck on the public rate card and quotes the selected vehicle', async () => {
  const options = {
    origin: { place: 'Cargo Rush', lat: null, lng: null }, max_drop_offs: 11, truck_routing_available: true,
    truck_sizes: [
      { id: 'small', name: 'Small Truck', cbm: 17, quotation_pricing_mode: 'combined', quotation_per_km_cents: 12000,
        quotation_weight_tier: { included_grams: 15000, base_cents: 150000, per_kg_cents: 4500 },
        quotation_distance_tier: { included_metres: 15000, base_cents: 12000 } },
      { id: 'standard', name: 'Standard Truck', cbm: 28, quotation_pricing_mode: 'distance', quotation_per_km_cents: 15000 },
    ],
  };
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path: 'rate-cards/trucking', component: TruckingRateCards }, { path: 'quotations', component: Builder }]),
    { provide: RoutePricing, useValue: { getOptions: async () => options } },
  ] }).overrideComponent(RouteTruckQuote, { remove: { imports: [RouteMap] }, add: { imports: [RouteMapStub] } });

  const harness = await RouterTestingHarness.create('/rate-cards/trucking');
  await harness.fixture.whenStable();
  const rows = [...harness.routeNativeElement!.querySelectorAll('tbody tr')];
  expect(rows).toHaveLength(2);
  expect(harness.routeNativeElement!.querySelector('thead th:nth-child(2)')?.textContent).toBe('Truck size');
  expect([...rows[0].children].map(cell => cell.textContent?.trim())).toEqual([
    'Small Truck', '17 CBM', '15 kg · ₱1,500.00', '₱45.00', '15 km · ₱120.00', '₱120.00', 'Quote',
  ]);
  expect(rows[0].querySelector('br')).toBeNull();
  expect(rows[1].textContent).toContain('₱150.00');
  expect(harness.routeNativeElement!.textContent).toContain('from the first km');
  expect(harness.routeNativeElement!.querySelector('a[appTruckingRateCard]')?.getAttribute('href'))
    .toMatch(/\/trucking-rate-card\.pdf\?download=1$/);
  await harness.navigateByUrl(rows[0].querySelector('a')!.getAttribute('href')!, Builder);
  await harness.fixture.whenStable();
  expect(harness.routeNativeElement!.querySelector<HTMLSelectElement>('#route-truck-size')?.value).toBe('small');
  expect(harness.routeNativeElement!.textContent).toContain('₱45.00 per extra kg');
});

it('opens mapped trucking inside New quotation and saves the ordered route and price', async () => {
  // A Vitest worker may have no localStorage or share it with another test.
  const storage = new Map<string, string>();
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => storage.get(key) ?? null,
    setItem: (key: string, value: string) => { storage.set(key, value); },
  });
  onTestFinished(() => { vi.unstubAllGlobals(); });

  const origin = { place: 'Cargorush Trucking Services', lat: 8.5, lng: 124.59 };
  const first = { place: 'East dock', lat: 8.45, lng: 124.63 };
  const last = { place: 'West warehouse', lat: 8.23, lng: 124.24 };
  const measure = vi.fn(async (stops: NamedRoutePoint[]) => ({ metres: 15250, legs: [6250, 9000], path: stops, source: 'truck' }));
  const options = {
    origin, max_drop_offs: 11, truck_routing_available: true,
    truck_sizes: [{ id: 'small', name: 'Small Truck', cbm: 17, quotation_per_km_cents: 5000 }],
  };
  const updated = { ...options, truck_sizes: [{ ...options.truck_sizes[0], quotation_per_km_cents: 6000 }] };
  const save = vi.fn((_changes: RouteRateChange[], newVehicles: NewRouteVehicle[]) => of({
    ...updated,
    truck_sizes: [...updated.truck_sizes, ...newVehicles.map((vehicle) => ({ ...vehicle, id: vehicle.name }))],
  }));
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
  const printPricing = page.querySelector<HTMLAnchorElement>('a[appTruckingRateCard]')!;
  expect(printPricing.getAttribute('href')).toMatch(/\/api\/v1\/quotations\/trucking-rate-card\.pdf$/);
  expect(printPricing.target).toBe('_blank');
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
  expect(page.textContent).toContain('Pricing may change during the trip');
  expect(page.textContent).toContain('waiting time or demurrage');
  expect(button('Download PDF')).toBeTruthy();
  expect(button('Print').disabled).toBe(true);
  const truckSchedule = (name: string) => TestBed.inject(HttpTestingController).expectOne(
    ({ url, params }) => url.endsWith('/api/v1/quotations/trucking-charges') && params.get('truck_name') === name,
  );
  const smallSchedule = truckSchedule('Small Truck');
  expect(smallSchedule.request.params.get('truck_size_id')).toBe('small');
  expect(smallSchedule.request.params.has('provisional_rates')).toBe(false);
  smallSchedule.flush({
    data: [{ title: 'Waiting time and demurrage', has_unset_rates: true, terms: [{ label: 'Small Truck', charges: [
      { when: 'Waiting exceeds the allowance.', rate: 'Confirm rate before dispatch' },
    ] }] }],
  });
  await harness.fixture.whenStable();
  page.querySelector<HTMLInputElement>('.provisional-option input')!.click();
  await harness.fixture.whenStable();
  const provisional = truckSchedule('Small Truck');
  expect(provisional.request.params.get('provisional_rates')).toBe('1');
  provisional.flush({
    data: [{ title: 'Waiting time and demurrage · Provisional rates', has_unset_rates: true, terms: [{ label: 'Small Truck', charges: [
      { when: 'Waiting exceeds the allowance.', rate: 'PHP 350 per hour' },
      { when: 'Demurrage applies.', rate: '50% of the trucking rate', freight_bp: 5000 },
    ] }] }],
  });
  await harness.fixture.whenStable();
  expect(page.querySelector('app-freight-charge-schedule')?.textContent).toContain('₱381.25 at this estimate');
  expect(page.querySelector('app-freight-charge-schedule')?.textContent).toContain('₱350 per hour');
  expect(button('Print').disabled).toBe(false);
  button('Save quotation').click();
  await harness.fixture.whenStable();
  const store = TestBed.inject(QuoteStore);
  expect(store.saved()).toHaveLength(1);
  const saved = store.saved()[0];
  expect(new QuoteStore().saved()).toEqual([saved]);
  expect(saved.estimate.routeStops).toEqual(['East dock', 'West warehouse']);
  expect(saved.estimate.total).toBe(762.5);
  expect(saved.estimate.provisionalRates).toBe(true);

  const dialog = page.querySelector('dialog')!;
  dialog.showModal = vi.fn(() => { dialog.open = true; });
  button('Rate settings').click();
  await harness.fixture.whenStable();
  expect(dialog.open).toBe(true);
  dialog.querySelector('details')!.open = true;
  const price = dialog.querySelector<HTMLInputElement>('input[formcontrolname="rate"]')!;
  price.value = '60';
  price.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  button('Save rates').click();
  await harness.fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith([{ id: 'small', quotation_per_km_cents: 6000 }], []);
  expect(page.textContent).toContain('₱915.00');
  expect(truckSchedule('Small Truck').request.params.has('provisional_rates')).toBe(false);
  expect(map.pins().map((pin) => pin.point)).toEqual([origin, first, last]);
  expect(measure).toHaveBeenCalledTimes(1);
  expect(store.saved()[0].estimate.total).toBe(762.5);

  button('Add vehicle type').click();
  button('Add vehicle type').click();
  button('Add vehicle type').click();
  await harness.fixture.whenStable();
  const rows = dialog.querySelectorAll('.settings-vehicle');
  const setValue = (row: Element, field: string, value: string) => {
    const input = row.querySelector<HTMLInputElement>(`[formControlName="${field}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  setValue(rows[1], 'name', 'Cargo Van');
  setValue(rows[1], 'cbm', '5');
  setValue(rows[2], 'name', 'Box Truck');
  setValue(rows[2], 'cbm', '24');
  rows[0].querySelector('button')!.click();
  await harness.fixture.whenStable();
  expect(document.activeElement).toBe(rows[1].querySelector('[formControlName="name"]'));
  expect(rows[1].querySelector('input[formcontrolname="rate"]')).toBeNull();
  setValue(rows[1], 'includedKg', '5');
  setValue(rows[1], 'weightBase', '1500');
  setValue(rows[1], 'excessKgRate', '60');
  const boxMode = rows[2].querySelector<HTMLSelectElement>('select[formcontrolname="mode"]')!;
  boxMode.value = 'distance';
  boxMode.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  setValue(rows[2], 'rate', '81');
  setValue(rows[2], 'includedKm', '5');
  setValue(rows[2], 'distanceBase', '1500');
  button('Save rates').click();
  await harness.fixture.whenStable();
  expect(save).toHaveBeenLastCalledWith([], [
    { name: 'Cargo Van', cbm: 5, quotation_pricing_mode: 'weight', quotation_per_km_cents: null,
      quotation_weight_tier: { included_grams: 5000, base_cents: 150000, per_kg_cents: 6000 } },
    { name: 'Box Truck', cbm: 24, quotation_pricing_mode: 'distance', quotation_per_km_cents: 8100,
      quotation_distance_tier: { included_metres: 5000, base_cents: 150000 } },
  ]);
  const truck = page.querySelector<HTMLSelectElement>('#route-truck-size')!;
  truck.value = 'Cargo Van';
  truck.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  expect(page.textContent).not.toContain('₱915.00');
  const weight = page.querySelector<HTMLInputElement>('[name="cargo-weight"]')!;
  weight.value = '8.25';
  weight.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  expect(page.textContent).not.toContain('distance charge');
  expect(page.textContent).toContain('3.25 kg × ₱60.00/kg');
  expect(page.textContent).toContain('₱1,695.00');
  expect(page.querySelector('app-freight-charge-schedule')?.textContent).not.toContain('₱350 per hour');
  expect(button('Print').disabled).toBe(true);
  const pending = truckSchedule('Cargo Van');
  expect(pending.request.params.has('provisional_rates')).toBe(false);
  truck.value = 'Box Truck';
  truck.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  expect(page.querySelector('[name="cargo-weight"]')).toBeNull();
  expect(page.textContent).toContain('10.25 km × ₱81.00/km');
  expect(page.textContent).toContain('₱2,330.25');
  expect(pending.cancelled).toBe(true);
  truckSchedule('Box Truck').flush({
    data: [{ title: 'Waiting time and demurrage', terms: [{ label: 'Box Truck', charges: [
      { when: 'Additional waiting time.', rate: 'Confirm rate before dispatch' },
    ] }] }],
  });
  await harness.fixture.whenStable();
  expect(page.querySelector('app-freight-charge-schedule')?.textContent).toContain('Box Truck');
  expect(button('Print').disabled).toBe(false);
  expect(measure).toHaveBeenCalledTimes(1);

  const savedPage = await harness.navigateByUrl('/saved', SavedQuotes);
  expect(savedPage).toBeTruthy();
  expect(harness.routeNativeElement!.querySelector('.print-sheet')?.textContent).toContain('East dock');
  expect(truckSchedule('Small Truck').request.params.get('provisional_rates')).toBe('1');
  const download = harness.routeNativeElement!.querySelector<HTMLButtonElement>('app-quotation-pdf-button button')!;
  download.click();
  const request = TestBed.inject(HttpTestingController).expectOne((req) => req.url.endsWith('/api/v1/quotations/document.pdf'));
  expect(request.request.body).toMatchObject({
    saved_id: saved.id, truck_name: 'Small Truck', truck_size_id: 'small', provisional_rates: true,
    dropoffs: ['East dock', 'West warehouse'], route_metres: 15250,
    route_leg_metres: [6250, 9000], route_source: 'truck', route_pricing: { basis: 'distance', per_km_cents: 5000 },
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

it('quotes excess weight and distance using the Google Maps route and legs', async () => {
  const origin = { place: 'Cargorush Trucking Services', lat: 8.5006482, lng: 124.5928829 };
  const first = { place: 'First drop-off', lat: 8.60568, lng: 124.45890 };
  const last = { place: 'Second drop-off', lat: 8.50023, lng: 124.75596 };
  const pins = [origin, first, last].map(({ lat, lng }) => ({ lat, lng }));
  const smallTruck = {
    id: 'small', name: 'Small Truck', cbm: 17, quotation_pricing_mode: 'combined' as const,
    quotation_per_km_cents: 12000, quotation_distance_tier: { included_metres: 15000, base_cents: 12000 },
    quotation_weight_tier: { included_grams: 15000, base_cents: 150000, per_kg_cents: 4500 },
  };
  expect(calculateRouteCharges(smallTruck, 15000, 15000)?.lines).toEqual([
    { kind: 'weight', label: 'Starting weight charge', basis: 'First 15 kg', cents: 150000 },
    { kind: 'distance', label: 'Starting distance charge', basis: 'First 15 km', cents: 12000 },
  ]);
  expect(calculateRouteCharges(smallTruck, 176923, 25000)?.totalCents).toBe(2150076);
  const computeRoutes = vi.fn(async (_request: google.maps.routes.ComputeRoutesRequest) => ({
    routes: [{
      distanceMeters: 70819,
      path: pins,
      legs: [{ distanceMeters: 23634 }, { distanceMeters: 47183 }],
    } as google.maps.routes.Route],
    fallbackInfo: null,
    geocodingResults: null,
  }));
  TestBed.configureTestingModule({ providers: [{
    provide: RoutePricing,
    useValue: {
      getOptions: async () => ({
        origin: { place: 'CargoRush', lat: 8.6, lng: 124.6 }, max_drop_offs: 11, truck_routing_available: false,
        truck_sizes: [smallTruck],
      }),
      measure: (points: NamedRoutePoint[]) => drivingRoadRoute({ computeRoutes }, points.map(({ lat, lng }) => ({ lat, lng }))),
    },
  }] }).overrideComponent(RouteTruckQuote, { remove: { imports: [RouteMap] }, add: { imports: [RouteMapStub] } });

  const fixture = TestBed.createComponent(RouteTruckQuote);
  fixture.componentRef.setInput('details', blankQuote);
  const calculated = vi.fn();
  fixture.componentInstance.calculated.subscribe(calculated);
  await fixture.whenStable();

  const page = fixture.nativeElement as HTMLElement;
  const map = fixture.debugElement.query(By.directive(RouteMapStub)).componentInstance as RouteMapStub;
  const companyStart = page.querySelector<HTMLInputElement>('[name="company-start"]')!;
  expect(companyStart.checked).toBe(true);
  companyStart.click();
  await fixture.whenStable();
  expect(map.pins()).toEqual([]);
  expect(map.activeId()).toBe(0);
  map.picked.emit(origin);
  await fixture.whenStable();
  expect(map.activeId()).toBe(1);
  map.picked.emit(first);
  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add drop-off')!.click();
  map.picked.emit(last);
  const weight = page.querySelector<HTMLInputElement>('[name="cargo-weight"]')!;
  weight.value = '25';
  weight.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  page.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await fixture.whenStable();

  expect(computeRoutes).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
    fields: ['distanceMeters', 'path', 'legs'],
    origin: pins[0], intermediates: [{ location: pins[1], vehicleStopover: true }], destination: pins[2],
  }));
  expect(calculated).toHaveBeenLastCalledWith(expect.objectContaining({
    total: 8768.28, routeMetres: 70819, routeLegMetres: [23635, 47184], routeSource: 'driving',
    routeStops: [first.place, last.place], routePins: pins,
    routePricing: { basis: 'combined', perKmCents: 12000, includedMetres: 15000 },
    lines: [
      expect.objectContaining({ label: 'Starting weight charge', amount: 1500 }),
      expect.objectContaining({ label: 'Excess weight charge', amount: 450 }),
      expect.objectContaining({ label: 'Starting distance charge', basis: 'First 15 km', amount: 120 }),
      expect.objectContaining({ label: 'Excess distance charge', amount: 6698.28 }),
    ],
  }));
  expect(map.path()).toEqual(pins);
  expect(page.querySelector('[role="alert"]')).toBeNull();
  weight.value = '15';
  weight.dispatchEvent(new Event('input'));
  expect(calculated).toHaveBeenLastCalledWith(expect.objectContaining({ total: 8318.28 }));
  expect(computeRoutes).toHaveBeenCalledTimes(1);
});
