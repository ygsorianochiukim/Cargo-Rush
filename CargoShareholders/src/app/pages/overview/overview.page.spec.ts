import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { afterEach, describe, expect, it } from 'vitest';

import { environment } from '../../../environments/environment';
import { IdentityService } from '../../services/identity/identity.service';
import { periodInsights } from './period-insights';
import { OverviewPage } from './overview.page';
import { ShareholderDashboard } from './shareholder-dashboard.model';

describe('Shareholder overview', () => {
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/dashboard`;
  const zero = { groups: [], total_cents: 0 };
  const report: ShareholderDashboard = {
    asset_register: { count: 3, cost_cents: 145_525, missing_cost_count: 1 },
    today: '2026-06-08',
    cutoff: null,
    recent_cutoffs: [{ from: '2026-06-06', to: '2026-06-08' }],
    receivables_cents: 37_500,
    invoices: { issued_cents: 100_000, applied_cents: 62_500, outstanding_cents: 37_500, open_count: 2, overdue_cents: 9_000 },
    income: {
      range: { from: '2026-06-01', to: '2026-06-08' },
      revenue: { total_cents: 100_000, groups: [{ group: 'Sales', total_cents: 100_000,
        accounts: [{ id: 'a', name: 'Freight', code: '4010', balance_cents: 100_000 }] }] },
      expenses: {
        groups: [{ group: 'Operating expenses', total_cents: 50_000,
          accounts: [{ id: 'c', name: 'Fuel', code: '5010', balance_cents: 50_000 }] }],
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
      net_income_cents: 10_000,
      invoices: { issued_cents: 95_000, applied_cents: 70_000, outstanding_cents: 25_000, open_count: 1, overdue_cents: 0 },
      revenue: { total_cents: 20_000, groups: [{ group: 'Sales', total_cents: 20_000,
        accounts: [{ id: 'a', name: 'Freight', code: '4010', balance_cents: 20_000 }] }] },
      expenses: { total_cents: 10_000, groups: [{ group: 'Operating expenses', total_cents: 10_000,
        accounts: [{ id: 'b', name: 'Repairs', code: '5200', balance_cents: 10_000 }] }] },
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

  describe('Dashboard interactions', () => {
    function setup(canManage: boolean, dashboard = report) {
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
      http.expectOne(endpoint).flush({ data: dashboard });
      fixture.detectChanges();
      const page: HTMLElement = fixture.nativeElement;
      const button = (label: string) =>
        Array.from(page.querySelectorAll('button')).find(
          (element) => element.textContent?.trim() === label,
        );

      return { fixture, http, page, button };
    }

    afterEach(() => TestBed.inject(HttpTestingController).verify());

    it('switches the explanation with the selected chart column and links to matching invoices', () => {
      const { fixture, page, button } = setup(false);
      const panel = page.querySelector('app-decision-support')!;
      expect(panel.textContent).toContain('Net income rose by ₱400.00');
      button('Receivables')!.click();
      fixture.detectChanges();
      expect(panel.textContent).toContain('Receivables rose by ₱125.00');
      const popup = panel.querySelector('dialog')!;
      expect(popup.open).toBe(false);
      expect(popup.getAttribute('aria-label')).toBe('Receivables change');
      expect(popup.textContent).toContain('Payments on them fell by ₱75.00');
      const payments = panel.querySelector<HTMLButtonElement>('.category-toggle')!;
      expect(payments.textContent).toContain('Payments fell');
      expect(payments.getAttribute('aria-expanded')).toBe('false');
      payments.click();
      fixture.detectChanges();
      expect(panel.querySelector('.unfolded .driver')?.textContent).toContain('₱700.00 → ₱625.00');
      expect(panel.querySelector('a')?.getAttribute('href')).toBe(
        '/shareholder/financial-activity?from=2026-06-01&to=2026-06-08',
      );
      const slider = page.querySelector<HTMLInputElement>('app-financial-chart input')!;
      slider.value = '1';
      slider.dispatchEvent(new Event('input'));
      fixture.detectChanges();
      expect(panel.textContent).toContain('Expenses rose by ₱400.00');
      expect(popup.getAttribute('aria-label')).toBe('Expenses change');
      expect(popup.textContent).toContain('Fuel rose by ₱500.00');
      expect(panel.textContent).toContain('Fuel');
      expect(panel.querySelector('.unfolded .accounts')).toBeNull();
      expect(panel.querySelector('.reveal')?.hasAttribute('inert')).toBe(true);
    });

    it('pages the accounts in one category and closes it when another opens', () => {
      const sample = structuredClone(report);
      sample.income.expenses.groups[0].accounts = Array.from({ length: 5 }, (_, i) => ({
        id: 'cost' + i, name: 'Cost ' + i, code: '52' + i, balance_cents: 10_000,
      }));
      const { fixture, page, button } = setup(false, sample);
      const panel = page.querySelector('app-decision-support')!;
      const toggles = panel.querySelectorAll<HTMLButtonElement>('.category-toggle');
      toggles[1].click();
      fixture.detectChanges();
      expect(panel.querySelectorAll('.unfolded .driver')).toHaveLength(5);
      button('Next')!.click();
      fixture.detectChanges();
      expect(panel.querySelectorAll('.unfolded .driver')).toHaveLength(1);
      expect(panel.querySelector('.unfolded .accounts')?.textContent).toContain('Repairs');
      expect(button('Next')?.disabled).toBe(true);
      toggles[0].click();
      fixture.detectChanges();
      expect(toggles[1].getAttribute('aria-expanded')).toBe('false');
      expect(toggles[1].nextElementSibling?.hasAttribute('inert')).toBe(true);
      expect(toggles[0].nextElementSibling?.hasAttribute('inert')).toBe(false);
      expect(panel.querySelector('.unfolded .accounts')?.textContent).toContain('Freight');
      toggles[1].click();
      fixture.detectChanges();
      expect(panel.querySelector('.unfolded .accounts')?.textContent).toContain('Repairs');
    });

    it('renders financial and ownership figures for a read-only shareholder and reloads by period', () => {
      const { fixture, http, page, button } = setup(false);

      expect(page.textContent).toContain('₱1,000.00');
      expect(page.querySelector('.dash-split')?.textContent).toContain('₱1,200.35');
      expect(page.querySelector('.dash-tiles')?.textContent).toContain('+₱800.00');
      const assets = page.querySelector('a[href="/shareholder/assets"]');
      expect(assets?.textContent).toContain('₱1,455.25');
      expect(assets?.textContent).toContain('3 assets');
      expect(page.textContent).not.toContain('Gross profit');
      const receivablesCard = [...page.querySelectorAll('.portal-metric')].find((card) =>
        card.querySelector('h2')?.textContent?.includes('Receivables'),
      );
      expect(receivablesCard?.textContent).toContain('₱375.00');
      expect(receivablesCard?.querySelector('dialog')?.textContent).toContain(
        'Money customers still owed',
      );
      expect(receivablesCard?.querySelector('a')?.getAttribute('href')).toBe(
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
      const inspector = page.querySelector<HTMLInputElement>('app-financial-chart .dash-inspector')!;
      inspector.value = '0';
      inspector.dispatchEvent(new Event('input'));
      fixture.detectChanges();
      const tooltip = page.querySelector('.financial-tip');
      expect(tooltip?.textContent).toContain('Revenue');
      expect(tooltip?.textContent).toContain('₱1,000');
      expect(tooltip?.textContent).toContain('₱200');
      expect(tooltip?.textContent).toContain('₱800 higher');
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
      expect(receivablesCard?.querySelector('a')?.getAttribute('href')).toBe(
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
      expect(card?.closest('.portal-metric')?.textContent).toContain('₱140.00');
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

  it('ties changes to posted accounts, including accounts present in only one period', () => {
    const net = periodInsights(report, 'Net income');
    expect(net.delta).toBe(40_000);
    expect(net.categories.map(group => [group.label, group.impact])).toEqual([
      ['Sales', 80_000], ['Operating expenses', -40_000],
    ]);
    expect(net.categories[1].rows.map(row => row.impact)).toEqual([-50_000, 10_000]);
    expect(net.categories[1].rows[1].label).toBe('Repairs');
    const expenses = periodInsights(report, 'Expenses').categories;
    expect(expenses[0].impact).toBe(40_000);
    expect(expenses[0].rows.map(row => row.impact)).toEqual([50_000, -10_000]);
    const invoices = periodInsights(report, 'Receivables');
    expect(invoices.categories.map(row => row.impact)).toEqual([7_500, 5_000]);
    expect(invoices.review).toContain('₱90.00 past due');
    expect(invoices.daily).toBeNull();
  });

  it('keeps categories from the previous period and distinguishes identically named groups', () => {
    const sample = structuredClone(report);
    sample.income.expenses.groups[0].group = 'Sales';
    const { categories, delta } = periodInsights(sample, 'Net income');
    expect(categories.map(group => group.impact)).toEqual([80_000, -50_000, 10_000]);
    expect(categories.map(group => group.label)).toEqual([
      'Sales · Revenue', 'Sales · Expenses', 'Operating expenses',
    ]);
    expect(categories.reduce((total, group) => total + group.impact, 0)).toBe(delta);
  });

  it('handles unequal cutoffs, zero baselines, losses and missing evidence', () => {
    const sample = structuredClone(report);
    sample.income.range.from = '2026-06-07';
    sample.previous.revenue_cents = 0;
    sample.previous.revenue = zero;
    sample.previous.net_income_cents = -10_000;
    expect(periodInsights(sample, 'Revenue').daily).toEqual({ current: 50_000, prior: 0 });
    expect(periodInsights(sample, 'Revenue').percent).toBeNull();
    expect(periodInsights(sample, 'Net income').percent).toBeNull();
    sample.previous.net_income_cents = 100;
    expect(periodInsights(sample, 'Net income').categories).toHaveLength(0);
    delete sample.previous.invoices;
    expect(periodInsights(sample, 'Receivables').explanation).toContain('Check both periods');
  });
});
