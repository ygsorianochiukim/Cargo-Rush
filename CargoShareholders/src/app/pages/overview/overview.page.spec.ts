import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { afterEach, describe, expect, it } from 'vitest';

import { environment } from '../../../environments/environment';
import { IdentityService } from '../../services/identity/identity.service';
import { OverviewPage } from './overview.page';
import { ShareholderDashboard } from './shareholder-dashboard.model';

describe('Shareholder overview', () => {
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/dashboard`;
  const zero = { groups: [], total_cents: 0 };
  const report: ShareholderDashboard = {
    today: '2026-06-08',
    cutoff: null,
    recent_cutoffs: [{ from: '2026-06-06', to: '2026-06-08' }],
    receivables_cents: 37_500,
    income: {
      range: { from: '2026-06-01', to: '2026-06-08' },
      revenue: { ...zero, total_cents: 100_000 },
      expenses: {
        groups: [{ group: 'Operating expenses', total_cents: 50_000, accounts: [] }],
        total_cents: 50_000,
      },
      cost_of_services_cents: 40_000,
      gross_profit_cents: 60_000,
      net_income_cents: 50_000,
      gross_margin_pct: 60,
      net_margin_pct: 50,
    },
    previous: {
      range: { from: '2026-05-24', to: '2026-05-31' },
      revenue_cents: 20_000,
      expenses_cents: 10_000,
      gross_profit_cents: null,
      receivables_cents: 25_000,
      net_income_cents: 20_000,
    },
    balance_sheet: {
      as_of: '2026-06-08',
      assets: zero,
      liabilities: zero,
      equity: { ...zero, earnings_not_closed_cents: 0 },
      balanced: true,
    },
    billing: { billed_cents: 112_000, collected_cents: 50_000, supplier_payments_cents: 40_000 },
    cash_flow_account: {
      id: 'bank',
      name: 'Operating account',
      provider: 'Company Bank',
      last_four: '0412',
      remaining_balance_cents: 120_035,
      savings_balance_cents: 120_035,
      balance_recorded_at: '2026-06-08T02:00:00Z',
    },
    can_edit_cash_flow_account: false,
    share_register: {
      version: 3,
      holdings: [
        { name: 'First holder', shares: 75 },
        { name: 'Second holder', shares: 25 },
      ],
      updated_at: null,
      total_shares: 100,
    },
  };

  function setup(canManage: boolean) {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: IdentityService,
          useValue: { me: signal({ company_name: 'Cargo Rush' }), can: () => canManage },
        },
      ],
    });
    const http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(OverviewPage);
    fixture.detectChanges();
    http.expectOne(endpoint).flush({ data: report });
    fixture.detectChanges();
    const page: HTMLElement = fixture.nativeElement;
    const button = (label: string) =>
      Array.from(page.querySelectorAll('button')).find(
        (element) => element.textContent?.trim() === label,
      );

    return { fixture, http, page, button };
  }

  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('renders financial and ownership figures for a read-only shareholder and reloads by period', () => {
    const { fixture, http, page, button } = setup(false);

    expect(page.textContent).toContain('₱1,000.00');
    expect(page.textContent).not.toContain('Gross profit');
    const receivablesCard = [...page.querySelectorAll('.portal-metric')].find((card) =>
      card.querySelector('h2')?.textContent?.includes('Receivables'),
    );
    expect(receivablesCard?.textContent).toContain('₱375.00');
    expect(receivablesCard?.textContent).toContain(
      'Unpaid at period end on invoices issued in the range',
    );
    expect(receivablesCard?.getAttribute('href')).toBe(
      '/shareholder/financial-activity?from=2026-06-01&to=2026-06-08',
    );
    expect(page.textContent).toContain('75%');
    expect(page.querySelector('app-cash-flow-bank-account-card')?.textContent).toContain(
      '•••• 0412',
    );
    expect(page.querySelector('app-cash-flow-bank-account-card a')).toBeNull();
    expect(page.querySelector('app-cash-flow-bank-account-card')?.textContent).toContain(
      '₱1,200.35',
    );
    expect(button('Edit register')).toBeUndefined();
    expect(page.querySelectorAll('app-financial-chart .plot-column')).toHaveLength(8);
    const receivablesRow = [...page.querySelectorAll('app-financial-chart tbody tr')].find(
      (row) => row.querySelector('th')?.textContent?.trim() === 'Receivables',
    );
    expect(
      [...receivablesRow!.querySelectorAll('td')].map((cell) => cell.textContent?.trim()),
    ).toEqual(['₱375', '₱250']);
    expect(page.querySelector('#outstanding-heading')).toBeNull();

    button('Year to date')?.click();
    const request = http.expectOne(`${endpoint}?from=2026-01-01&to=2026-06-08`);
    request.flush({
      data: {
        ...report,
        income: { ...report.income, range: { from: '2026-01-01', to: '2026-06-08' } },
      },
    });
    fixture.detectChanges();
    expect(page.textContent).toContain('Jan 1, 2026');
    expect(receivablesCard?.getAttribute('href')).toBe(
      '/shareholder/financial-activity?from=2026-01-01&to=2026-06-08',
    );
  });

  it('reloads the cards and invoice link for a selected billing cutoff', async () => {
    const { fixture, http, page } = setup(false);
    await fixture.whenStable();
    const select = page.querySelector('select')!;
    select.value = select.options[1].value;
    select.dispatchEvent(new Event('change', { bubbles: true }));

    const range = report.recent_cutoffs[0];
    http.expectOne(`${endpoint}?cutoff=2026-06-06`).flush({
      data: {
        ...report,
        cutoff: range,
        receivables_cents: 14_000,
        income: { ...report.income, range },
      },
    });
    fixture.detectChanges();
    const card = page.querySelector('a[aria-label="View receivables for the selected cutoff"]');
    expect(card?.textContent).toContain('₱140.00');
    expect(card?.getAttribute('href')).toBe(
      '/shareholder/financial-activity?from=2026-06-06&to=2026-06-08',
    );
  });

  it('saves staged shareholdings with the version the manager opened', async () => {
    const { fixture, http, page, button } = setup(true);
    button('Edit register')?.click();
    fixture.detectChanges();
    await fixture.whenStable();

    const field = page.querySelector<HTMLInputElement>('fieldset input[type="number"]')!;
    field.value = '25';
    field.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    await fixture.whenStable();

    const form = field.closest('form')!;
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    const request = http.expectOne(`${environment.apiUrl}/api/v1/shareholders/register`);
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({
      version: 3,
      holdings: [
        { name: 'First holder', shares: 25 },
        { name: 'Second holder', shares: 25 },
      ],
    });
    request.flush({
      data: { ...report.share_register, ...request.request.body, version: 4, total_shares: 50 },
    });
    fixture.detectChanges();
    expect(page.textContent).toContain('50 shares recorded');
    expect(page.textContent).toContain('Share register saved.');
  });
});
