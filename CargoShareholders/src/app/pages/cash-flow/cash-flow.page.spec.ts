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
import { CashFlowBankAccount } from './cash-flow-bank-account';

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

  async function setup(canManage: boolean, path = url, canLink = false, account: CashFlowBankAccount | null = null) {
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
      .flush({ data: { report, cash_flow_account: account, can_edit_cash_flow_account: canLink } });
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

  it('opens Fund history with movement amounts and can filter it by activity', async () => {
    const { harness, http, page, button } = await setup(false);
    const history = `${environment.apiUrl}/api/v1/shareholders/cash-flow/history`;
    await harness.navigateByUrl(url + '?view=history');
    const transfer = {
      id: 1,
      kind: 'transfer',
      approver_name: 'Maria Reyes', recorder_name: 'Maria Reyes',
      recorded_at: '2026-06-08T02:00:00Z',
      savings_change_cents: -20_000,
      checking_change_cents: 20_000,
      cash_on_hand_change_cents: 0,
      company_fund_after_cents: 126_200,
      settled_amount_cents: null,
    };
    const payout = {
      ...transfer, id: 2, kind: 'loan_payout', recorder_name: 'John Cruz',
      funding_source: 'cash_on_hand', budget_subcategory: 'Crew Travel',
      savings_change_cents: 0, checking_change_cents: 0, cash_on_hand_change_cents: -10_000, settled_amount_cents: 10_000,
    };
    const allowance = {
      ...payout, id: 3, kind: 'trip_allowance', approver_name: null, budget_subcategory: null,
      company_fund_after_cents: null, settled_amount_cents: null,
    };
    http.expectOne(history + '?page=1').flush({ data: { entries: [transfer, payout, allowance], page: 1, last_page: 1, total: 3 } });
    harness.detectChanges();
    await harness.fixture.whenStable();
    const table = page.querySelector<HTMLTableElement>('app-cash-flow-history table')!;
    const [movement, loan, trip] = Array.from(table.tBodies[0].rows);
    const cell = (row: HTMLTableRowElement, heading: string) => {
      const index = Array.from(table.tHead!.rows[0].cells).findIndex(th => th.textContent.trim() === heading);
      return row.cells[index].textContent.trim();
    };
    expect(cell(movement, 'Activity')).toBe('Savings to Checking');
    expect(cell(movement, 'Payment source')).toBe('Savings');
    expect(cell(movement, 'Handled by')).toBe('Approved by Maria Reyes');
    expect(cell(movement, 'Savings')).toBe('-₱200.00');
    expect(cell(movement, 'Checking')).toBe('+₱200.00');
    expect(cell(movement, 'Fund after')).toBe('₱1,262.00');
    expect(cell(loan, 'Activity')).toBe('Loan disbursed');
    expect(cell(loan, 'Payment source')).toContain('Cash on Hand');
    expect(cell(loan, 'Payment source')).toContain('Crew Travel');
    expect(cell(loan, 'Handled by')).toContain('Approved by Maria Reyes');
    expect(cell(loan, 'Handled by')).toContain('Recorded by John Cruz');
    expect(cell(loan, 'Cash on hand')).toBe('-₱100.00');
    expect(loan.textContent).not.toContain('₱100.00 paid');
    expect(cell(trip, 'Activity')).toBe('Trip allowance');
    expect(cell(trip, 'Payment source')).toBe('Cash on Hand');
    expect(cell(trip, 'Handled by')).toBe('Recorded by John Cruz');
    expect(cell(trip, 'Fund after')).toBe('Unavailable');

    const type = page.querySelector<HTMLSelectElement>('select[name="type"]')!;
    type.value = 'budget';
    type.dispatchEvent(new Event('change', { bubbles: true }));
    button('Apply filters')!.click();
    http.expectOne(({ url, params }) => url === history && params.get('type') === 'budget').flush({
      data: { entries: [], page: 1, last_page: 1, total: 0 },
    });
    harness.detectChanges();
    expect(page.textContent).toContain('No fund activity matches these filters.');
    http.expectNone(endpoint);
  });

  const opening: CashFlowBankAccount = {
    id: null, name: null, provider: null, last_four: null, balance_recorded_at: null,
    remaining_balance_cents: null, cash_on_hand_cents: 5_000, checking_balance_cents: 20_000,
    savings_balance_cents: 100_000, fund_version: 2, company_fund_cents: 125_000,
  };

  it('keeps refunds unavailable to a viewer with a one-time balance edit grant', async () => {
    const { button } = await setup(false, url, true, opening);
    expect(button('Refund to Savings')).toBeUndefined();
  });

  it('previews the selected source, protects retries and shows the returned Savings balance', async () => {
    const { harness, http, page, button } = await setup(true, url, false, opening);
    const path = `${environment.apiUrl}/api/v1/shareholders/cash-flow-account/refunds`;
    button('Refund to Savings')!.click();
    harness.detectChanges();
    await harness.fixture.whenStable();
    const amount = page.querySelector<HTMLInputElement>('input[name="refund_amount"]')!;
    amount.value = '75.25';
    amount.dispatchEvent(new Event('input', { bubbles: true }));
    harness.detectChanges();
    expect(button('Confirm refund')?.disabled).toBe(true);
    expect(page.textContent).toContain('exceeds the available');
    const select = page.querySelector<HTMLSelectElement>('select[name="refund_source"]')!;
    select.value = 'checking';
    select.dispatchEvent(new Event('change', { bubbles: true }));
    harness.detectChanges();
    await harness.fixture.whenStable();
    harness.detectChanges();
    expect(page.textContent).toContain('Checking ₱124.75');
    expect(page.textContent).toContain('Savings ₱1,075.25');
    button('Confirm refund')!.click();
    harness.detectChanges();
    const request = http.expectOne({ url: path, method: 'POST' });
    expect(request.request.body).toEqual({
      source: 'checking', amount_cents: 7525, fund_version: 2, request_key: expect.any(String),
    });
    request.flush({}, { status: 503, statusText: 'Unavailable' });
    harness.detectChanges();
    await harness.fixture.whenStable();
    harness.detectChanges();
    button('Confirm refund')!.click();
    const retry = http.expectOne({ url: path, method: 'POST' });
    expect(retry.request.body).toEqual(request.request.body);
    retry.flush({ data: { ...opening, checking_balance_cents: 12_475, savings_balance_cents: 107_525, fund_version: 3 } });
    harness.detectChanges();
    expect(button('Confirm refund')).toBeUndefined();
    expect(page.textContent).toContain('Refund to Savings recorded');
    expect(page.textContent).toContain('₱1,075.25');
    expect(page.textContent).toContain('₱1,250.00');
  });

  it('records the cash and bank balances, locks them, and restores them after a fresh grant', async () => {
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
    expect(button('Save primary account')?.disabled).toBe(false);
    const fields = {
      cash_on_hand_cents: '50.25',
      checking_balance_cents: '-15',
      savings_balance_cents: '1,200.35',
    };
    for (const [name, value] of Object.entries(fields)) {
      const input = page.querySelector<HTMLInputElement>(`input[name="${name}"]`)!;
      input.value = value;
      input.dispatchEvent(new Event('input', { bubbles: true }));
    }
    harness.detectChanges();
    expect(button('Save primary account')?.disabled).toBe(false);
    select.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    const request = http.expectOne({ url: accountEndpoint, method: 'PUT' });
    const balances = {
      remaining_balance_cents: 120_035,
      cash_on_hand_cents: 5_025,
      checking_balance_cents: -1_500,
      savings_balance_cents: 120_035,
    };
    expect(request.request.body).toEqual({
      payment_source_id: bank.id,
      fund_version: 0,
      ...balances,
    });
    const linkedBank = {
      ...bank,
      ...balances,
      fund_version: 1,
      company_fund_cents: 123_560,
      balance_recorded_at: '2026-06-08T02:00:00Z',
    };
    request.flush({ data: linkedBank });
    harness.detectChanges();
    expect(page.querySelector('app-cash-flow-bank-account-card')?.textContent).toContain(
      '•••• 0412',
    );
    expect(page.textContent).toContain('₱1,200.35');
    const balanceText = page.querySelector('app-cash-flow-bank-account-card')?.textContent;
    for (const text of ['Company fund', '₱1,235.60', 'Cash on hand', 'Checking', 'Savings', '₱50.25', '-₱15.00']) {
      expect(balanceText).toContain(text);
    }
    expect(page.textContent).toContain('saved and locked');
    expect(button('Edit account or balances')).toBeUndefined();
    expect(button('Transfer funds')).toBeUndefined();
    expect(page.textContent).toContain('Request fund transfers in Treasury → Budget Requests.');

    button('Refresh')!.click();
    http
      .expectOne({ url: endpoint, method: 'GET' })
      .flush({ data: { report, cash_flow_account: linkedBank, can_edit_cash_flow_account: true } });
    harness.detectChanges();
    button('Edit account or balances')!.click();
    http.expectOne({ url: `${accountEndpoint}/options`, method: 'GET' }).flush({ data: [bank] });
    harness.detectChanges();
    await harness.fixture.whenStable();
    for (const [name, value] of Object.entries(fields)) {
      expect(page.querySelector<HTMLInputElement>(`input[name="${name}"]`)?.value).toBe(value);
    }

    expect(button('Transfer funds')).toBeUndefined();
  });
});
