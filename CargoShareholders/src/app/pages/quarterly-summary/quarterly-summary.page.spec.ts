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

it('shows the selected year and opens a quarter on the dashboard with the same dates', async () => {
  HTMLElement.prototype.scrollTo ??= () => {};
  TestBed.configureTestingModule({
    providers: [
      provideHttpClient(),
      provideHttpClientTesting(),
      provideRouter(routes),
      {
        provide: IdentityService,
        useValue: {
          me: signal({ company_name: 'Cargo Rush' }),
          can: () => false,
          canViewShareholders: () => true,
        },
      },
    ],
  });

  const api = `${environment.apiUrl}/api/v1/shareholders`;
  const harness = await RouterTestingHarness.create('/shareholder/quarterly-summary');
  const http = TestBed.inject(HttpTestingController);
  const row = {
    quarter: 1,
    range: { from: '2026-01-01', to: '2026-03-31' },
    in_progress: false,
    revenue_cents: 40_000,
    expenses_cents: 20_000,
    receivables_cents: 13_000,
    net_income_cents: 20_000,
  };
  http
    .expectOne(`${api}/quarterly-summary`)
    .flush({ data: { year: 2026, current_year: 2026, quarters: [row] } });
  harness.detectChanges();
  await harness.fixture.whenStable();
  const page = harness.routeNativeElement!;
  expect(page.querySelector('tbody')?.textContent).toContain('₱130.00');

  const year = page.querySelector<HTMLInputElement>('input[name="year"]')!;
  year.value = '2025';
  year.dispatchEvent(new Event('input', { bubbles: true }));
  year.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  const range = { from: '2025-01-01', to: '2025-03-31' };
  http.expectOne(`${api}/quarterly-summary?year=2025`).flush({
    data: { year: 2025, current_year: 2026, quarters: [{ ...row, range }] },
  });
  harness.detectChanges();

  const link = page.querySelector<HTMLAnchorElement>('tbody a')!;
  expect(link.textContent?.trim()).toBe('Q1 2025');
  await harness.navigateByUrl(link.getAttribute('href')!);
  http.expectOne(`${api}/dashboard?from=2025-01-01&to=2025-03-31`).flush(null, {
    status: 500,
    statusText: 'Test response',
  });
  http.verify();
});
