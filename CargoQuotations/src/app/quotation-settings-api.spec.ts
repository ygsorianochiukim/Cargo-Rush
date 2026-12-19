import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom } from 'rxjs';
import { afterEach, expect, it } from 'vitest';
import { QuotationSettingsApi } from './quotation-settings-api';

afterEach(() => {
  TestBed.inject(HttpTestingController).verify();
  document.cookie = 'XSRF-TOKEN=; path=/; max-age=0';
});

it('uses the Cargo Rush session and adds the decoded CSRF token to settings writes', async () => {
  TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
  const api = TestBed.inject(QuotationSettingsApi);
  const http = TestBed.inject(HttpTestingController);
  const settings = { origin: { place: 'Cargo Rush' }, truck_sizes: [{ id: 'small', quotation_per_km_cents: 6449 }] };
  const signIn = firstValueFrom(api.signIn('manager@example.test', 'test only'));
  const cookie = http.expectOne((request) => request.url.endsWith('/sanctum/csrf-cookie'));
  expect(cookie.request.withCredentials).toBe(true);
  document.cookie = 'XSRF-TOKEN=test%2Btoken%3D; path=/';
  cookie.flush(null, { status: 204, statusText: 'No Content' });

  const login = http.expectOne((request) => request.url.endsWith('/api/v1/login'));
  expect(login.request.withCredentials).toBe(true);
  expect(login.request.headers.get('X-XSRF-TOKEN')).toBe('test+token=');
  login.flush({ data: {} });
  const load = http.expectOne((request) => request.url.endsWith('/api/v1/quotations/settings'));
  expect(load.request.withCredentials).toBe(true);
  load.flush({ data: settings });
  await expect(signIn).resolves.toEqual(settings);

  const updates = [{ id: 'small', quotation_per_km_cents: 7000 }];
  const newVehicles = [{ name: 'Cargo Van', cbm: 4, quotation_per_km_cents: 3750 }];
  const save = firstValueFrom(api.save(updates, newVehicles));
  http.expectOne((request) => request.url.endsWith('/sanctum/csrf-cookie'))
    .flush(null, { status: 204, statusText: 'No Content' });
  const write = http.expectOne((request) => request.method === 'PUT' && request.url.endsWith('/api/v1/quotations/settings'));
  expect(write.request.body).toEqual({ rates: updates, new_truck_sizes: newVehicles });
  expect(write.request.withCredentials).toBe(true);
  expect(write.request.headers.get('X-XSRF-TOKEN')).toBe('test+token=');
  write.flush({ data: { ...settings, truck_sizes: updates } });
  await expect(save).resolves.toMatchObject({ truck_sizes: updates });
});
