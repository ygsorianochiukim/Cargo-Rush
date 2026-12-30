import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { expect, it } from 'vitest';

import { environment } from '../../../environments/environment';
import { routes } from '../../app.routes';
import { IdentityService } from '../../services/identity/identity.service';

it('opens the read-only register, distinguishes missing and zero costs and filters the total', async () => {
  HTMLElement.prototype.scrollTo ??= () => {};
  TestBed.configureTestingModule({
    providers: [
      provideHttpClient(),
      provideHttpClientTesting(),
      provideRouter(routes),
      {
        provide: IdentityService,
        useValue: { me: signal({ name: 'Viewer' }), canViewShareholders: () => true },
      },
    ],
  });
  const harness = await RouterTestingHarness.create('/shareholder/assets');
  const http = TestBed.inject(HttpTestingController);
  const page = harness.routeNativeElement!;
  const request = () => http.expectOne(req => req.url === environment.apiUrl + '/api/v1/shareholders/assets' && req.method === 'GET');
  const asset = {
    id: '1', name: 'Desk', tag: 'A-01', category: 'Furniture', purchased_on: '2026-12-05',
    condition: 'good', status: 'available', cost_cents: 120_025,
  };
  const data = {
    totals: { count: 3, missing_cost_count: 1, cost_cents: 120_025 },
    records: [asset, { ...asset, id: '2', name: 'Printer', cost_cents: null }, { ...asset, id: '3', name: 'Chair', cost_cents: 0 }],
    page: 1, last_page: 1, per_page: 5,
  };
  const initial = request();
  expect(initial.request.params.get('per_page')).toBe('5');
  initial.flush({ data });
  harness.detectChanges();
  expect(page.querySelector('a[href="/shareholder/assets"]')).toBeTruthy();
  expect(page.querySelector('[role="status"]')?.textContent).toContain('₱1,200.25');
  const rows = page.querySelectorAll('tbody tr');
  expect(rows).toHaveLength(3);
  expect(rows[0].textContent).toContain('A-01');
  expect(rows[1].textContent).toContain('Not recorded');
  expect(rows[2].textContent).toContain('₱0.00');

  const size = page.querySelector<HTMLSelectElement>('nav[aria-label="Asset pages"] select')!;
  size.value = '10';
  size.dispatchEvent(new Event('change'));
  const resized = request();
  expect(resized.request.params.get('per_page')).toBe('10');
  expect(resized.request.params.get('page')).toBe('1');
  const expanded = { ...data, per_page: 10, last_page: 2, totals: { ...data.totals, count: 11 } };
  resized.flush({ data: expanded });
  harness.detectChanges();
  page.querySelector<HTMLButtonElement>('nav[aria-label="Asset pages"] button:last-child')!.click();
  const second = request();
  expect(second.request.params.get('page')).toBe('2');
  second.flush({ data: { ...expanded, page: 2, records: [asset] } });
  harness.detectChanges();
  expect(page.querySelector('nav[aria-label="Asset pages"]')?.textContent).toContain('11–11 of 11');

  const search = page.querySelector<HTMLInputElement>('input[type="search"]')!;
  search.value = 'Printer';
  search.dispatchEvent(new Event('input'));
  await new Promise(resolve => setTimeout(resolve, 300));
  const filtered = request();
  expect(filtered.request.params.get('search')).toBe('Printer');
  expect(filtered.request.params.get('page')).toBe('1');
  expect(filtered.request.params.get('per_page')).toBe('10');
  filtered.flush({ data: { ...data, totals: { count: 1, missing_cost_count: 1, cost_cents: 0 }, records: [data.records[1]] } });
  harness.detectChanges();
  expect(page.querySelector('[role="status"]')?.textContent).toContain('Not recorded');
  expect(page.querySelectorAll('tbody tr')).toHaveLength(1);
  http.verify();
});
