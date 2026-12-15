import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { afterEach, describe, expect, it } from 'vitest';

import { environment } from '../../../environments/environment';
import { routes } from '../../app.routes';
import { IdentityService } from '../../services/identity/identity.service';
import { CashReport, MonthField, monthlyFields } from './cash-report';

describe('Cash Flow menu', () => {
  const url = '/shareholder/cash-flow';
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/cash-report`;
  const zeroMonth = Object.fromEntries(
    Object.keys(monthlyFields).map((field) => [field, 0]),
  ) as Record<MonthField, number>;
  const report: CashReport = {
    version: 1,
    published_at: '2026-06-08T02:00:00Z',
    reserve: 50_000,
    delayed_receipt: 20_000,
    first_week_ending: '2026-06-07',
    months: [
      { ...zeroMonth, month: '2026-04', opening: 75_000, book_cash: 75_000 },
      { ...zeroMonth, month: '2026-05', opening: 75_000, book_cash: 75_000 },
    ],
    weeks: Array.from({ length: 4 }, () => ({
      customer_receipts: 20_000,
      other_receipts: 0,
      fuel_tolls_crew: 40_000,
      subcontractors: 0,
      other_payments: 0,
      principal_equipment: 0,
    })),
  };

  async function setup(canManage: boolean, path = url, canLink = false) {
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
            can: () => canManage,
            canViewShareholders: () => true,
          },
        },
      ],
    });
    const harness = await RouterTestingHarness.create(path);
    const http = TestBed.inject(HttpTestingController);
    http
      .expectOne({ url: endpoint, method: 'GET' })
      .flush({ data: { report, cash_flow_account: null, can_edit_cash_flow_account: canLink } });
    harness.detectChanges();
    const page = harness.routeNativeElement!;
    const button = (label: string) =>
      Array.from(page.querySelectorAll('button')).find(
        (element) => element.textContent?.trim() === label,
      );
    return { harness, http, page, button };
  }

  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('has its own sidebar entry and loads the three report views without reloading data', async () => {
    const { harness, http, page, button } = await setup(false);
    expect(page.querySelector(`a[href="${url}"]`)?.getAttribute('aria-current')).toBe('page');
    expect(
      page.querySelector('a[href="/shareholder"][title="Dashboard"]')?.getAttribute('aria-current'),
    ).toBeNull();
    expect(page.querySelectorAll('.plot-column')).toHaveLength(2);
    expect(page.querySelectorAll('.plot-lines polyline')).toHaveLength(2);
    expect(page.querySelectorAll('.plot-point')).toHaveLength(8);
    expect(page.querySelector('.plot-reserve')).toBeTruthy();
    expect(button('Edit cash report')).toBeUndefined();

    const monthly = page.querySelector<HTMLAnchorElement>('a[href$="?view=monthly"]')!;
    monthly.click();
    await harness.fixture.whenStable();
    harness.detectChanges();
    expect(TestBed.inject(Router).url).toBe(url + '?view=monthly');
    expect(page.querySelector('table[aria-label="Monthly cash detail"]')?.textContent).toContain(
      'May 2026',
    );
    expect(page.querySelectorAll('.plot-column')).toHaveLength(2);
    expect(page.querySelectorAll('.plot-lines polyline')).toHaveLength(0);

    await harness.navigateByUrl(url + '?view=outlook');
    expect(page.querySelectorAll('.plot-lines polyline')).toHaveLength(2);
    expect(
      page.querySelector('table[aria-label="Four-week forecast detail"]')?.textContent,
    ).toContain('Reserve target');
    http.expectNone(endpoint);
  });

  it('lets a manager publish from a direct report link and updates the visible figures', async () => {
    const { harness, http, page, button } = await setup(true, url + '?view=monthly');
    expect(button('Link account')).toBeUndefined();
    button('Edit cash report')!.click();
    harness.detectChanges();
    await harness.fixture.whenStable();
    const reserve = page.querySelector<HTMLInputElement>('input[name="reserve"]')!;
    reserve.value = '525.50';
    reserve.dispatchEvent(new Event('input', { bubbles: true }));
    page
      .querySelector('app-cash-report-panel form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    const save = http.expectOne({ url: endpoint, method: 'PUT' });
    expect(save.request.body).toMatchObject({ version: 1, reserve: 52_550 });
    save.flush({ data: { ...report, version: 2, reserve: 52_550 } });
    harness.detectChanges();
    expect(page.querySelector('table[aria-label="Monthly cash detail"]')).toBeTruthy();
    await harness.navigateByUrl(url);
    expect(page.querySelector('app-cash-report-panel')!.textContent).toContain('₱525.50');
  });

  it('saves a recorded balance, locks the account, and opens editing after a fresh grant', async () => {
    const { harness, http, page, button } = await setup(false, url, true);
    const bank = {
      id: 'bank',
      name: 'Operating account',
      provider: 'Company Bank',
      last_four: '0412',
    };
    const accountEndpoint = `${environment.apiUrl}/api/v1/shareholders/cash-flow-account`;

    expect(button('Edit cash report')).toBeUndefined();
    button('Link account')!.click();
    http.expectOne({ url: `${accountEndpoint}/options`, method: 'GET' }).flush({ data: [bank] });
    harness.detectChanges();
    await harness.fixture.whenStable();

    const select = page.querySelector<HTMLSelectElement>('select[name="payment_source_id"]')!;
    select.value = bank.id;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    harness.detectChanges();
    expect(button('Save primary account')?.disabled).toBe(true);
    const balance = page.querySelector<HTMLInputElement>('input[name="remaining_balance"]')!;
    balance.value = '1200.35';
    balance.dispatchEvent(new Event('input', { bubbles: true }));
    harness.detectChanges();
    expect(button('Save primary account')?.disabled).toBe(false);
    select.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    const request = http.expectOne({ url: accountEndpoint, method: 'PUT' });
    expect(request.request.body).toEqual({
      payment_source_id: bank.id,
      remaining_balance_cents: 120_035,
    });
    const linkedBank = {
      ...bank,
      remaining_balance_cents: 120_035,
      balance_recorded_at: '2026-06-08T02:00:00Z',
    };
    request.flush({ data: linkedBank });
    harness.detectChanges();
    expect(page.querySelector('app-cash-flow-bank-account-card')?.textContent).toContain(
      '•••• 0412',
    );
    expect(page.textContent).toContain('₱1,200.35');
    expect(page.textContent).toContain('saved and locked');
    expect(button('Edit account or balance')).toBeUndefined();

    button('Refresh')!.click();
    http
      .expectOne({ url: endpoint, method: 'GET' })
      .flush({ data: { report, cash_flow_account: linkedBank, can_edit_cash_flow_account: true } });
    harness.detectChanges();
    button('Edit account or balance')!.click();
    http.expectOne({ url: `${accountEndpoint}/options`, method: 'GET' }).flush({ data: [bank] });
    harness.detectChanges();
    await harness.fixture.whenStable();
    expect(page.querySelector<HTMLInputElement>('input[name="remaining_balance"]')?.value).toBe(
      '1200.35',
    );
  });
});
