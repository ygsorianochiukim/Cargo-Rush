import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { expect, it } from 'vitest';

import { environment } from '../../../environments/environment';
import { IdentityService } from '../../services/identity/identity.service';
import { SharePurchase, SharesReport } from './shares.model';
import { SharesPage } from './shares.page';

it('submits a purchase at the displayed price and links certificates only for completed purchases', async () => {
  TestBed.configureTestingModule({ providers: [
    provideHttpClient(),
    provideHttpClientTesting(),
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => false } },
  ] });
  const http = TestBed.inject(HttpTestingController);
  const fixture = TestBed.createComponent(SharesPage);
  const page = fixture.nativeElement as HTMLElement;
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/shares`;
  const report: SharesReport = {
    availability: { authorized_shares: 100, issued_shares: 20, unit_price_cents: 1500, available_shares: 80 },
    purchases: [],
    page: 1,
    per_page: 10,
    total: 0,
  };
  const pending: SharePurchase = {
    id: '01JTESTPENDING', company_name: 'Cargo Rush', buyer_name: 'Shareholder',
    shares: 4, unit_price_cents: 1500, total_cents: 6000, status: 'pending',
    requested_at: '2026-12-10T00:00:00Z', decided_at: null, payment_reference: null,
    certificate_number: null,
  };
  http.expectOne(endpoint + '?page=1').flush({ data: report });
  fixture.detectChanges();
  await fixture.whenStable();
  const quantity = page.querySelector<HTMLInputElement>('input[name="quantity"]')!;
  quantity.value = '4';
  quantity.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  page.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));

  const request = http.expectOne(endpoint + '/purchases');
  expect(request.request.method).toBe('POST');
  expect(request.request.body).toEqual({ shares: 4, unit_price_cents: 1500, request_key: expect.any(String) });
  request.flush({ data: pending });
  http.expectOne(endpoint + '?page=1').flush({ data: {
    ...report,
    purchases: [
      pending,
      { ...pending, id: '01JTESTCOMPLETE', status: 'completed', certificate_number: 'SC-01JTESTCOMPLETE' },
    ],
    total: 2,
  } });
  fixture.detectChanges();
  const links = page.querySelectorAll('table a');
  expect(links).toHaveLength(1);
  expect(links[0].getAttribute('href')).toBe('/shareholder/shares/certificates/01JTESTCOMPLETE');
  expect(page.textContent).toContain('Awaiting payment');
  http.verify();
});
