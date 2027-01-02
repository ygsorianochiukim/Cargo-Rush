import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ExpenseService } from '../../services/expense/expense.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Confirm } from '../../shared/confirm';
import { ExpensesPage } from './expenses.page';

it('shows searchable payment pills separately from the category and details', () => {
  const methods = ['Credit card', 'Checking', 'Cash on hand', 'Savings', 'Credit card · settled from Checking', null];
  const lines = methods.map((paid_with, index) => ({
    key: String(index), date: '2026-12-29', category: 'Operating expenses', kind: 'Supplies',
    description: 'Office store', amount_cents: 100, paid_with,
    credit_card_label: index === 0 ? 'Fleet Visa 0412' : null,
    budget_subcategory: index === 3 ? 'Reserve' : null,
  }));
  const range = { from: '2026-12-01', to: '2026-12-31' };
  TestBed.configureTestingModule({
    providers: [
      provideRouter([]), provideHttpClient(), provideHttpClientTesting(),
      { provide: IdentityService, useValue: { can: () => true } },
      { provide: ExpenseService, useValue: {
        list: () => of({ data: [] }), categories: () => of([]), report: () => of({ range }),
        overview: () => of({ range, lines, total_cents: 600, truck_payments: [] }),
      } },
    ],
  });
  const fixture = TestBed.createComponent(ExpensesPage);
  fixture.detectChanges();
  fixture.detectChanges();
  const root: HTMLElement = fixture.nativeElement;
  const rows = root.querySelectorAll<HTMLTableRowElement>('tbody tr');
  expect(rows[0].cells[1].textContent.trim()).toBe('Operating expenses');
  expect(rows[0].cells[2].textContent.trim()).toBe('Office store');
  const pills = [...rows].map(row => row.cells[4].querySelector('.rounded-full'));
  expect(pills.slice(0, 4).map(pill => pill?.textContent?.trim())).toEqual(methods.slice(0, 4));
  expect(new Set(pills.slice(0, 4).map(pill => pill?.className)).size).toBe(4);
  expect(pills[4]?.textContent?.trim()).toBe('Credit card');
  expect(rows[0].cells[4].textContent).toContain('Fleet Visa 0412');
  expect(rows[3].cells[4].textContent).toContain('Reserve');
  expect(rows[4].cells[4].textContent).toContain('Settled from Checking');
  expect(rows[5].cells[4].textContent.trim()).toBe('—');

  const search = root.querySelector<HTMLInputElement>('input[type="search"]')!;
  search.value = 'credit card';
  search.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  expect(root.querySelectorAll('tbody tr')).toHaveLength(2);
});

async function archivePage(manage = true) {
  const range = { from: '2026-12-01', to: '2026-12-31' };
  const expense = {
    id: 'e1', category_name: 'Supplies', date: '2026-12-20', amount_cents: 12525, currency: 'PHP',
    payee: 'Paper store', reference: 'OR-22', cash_flow_payment_id: 'p1', cash_flow_payment_source: 'checking',
    archive_version: 'version1', status: 'active',
  };
  const lines = ['expense', 'payroll', 'fuel_log', 'trip', 'supplier_bill'].map((source, i) => ({
    key: String(i), source, record_id: expense.id, kind: 'Supplies', description: 'Paper store',
    date: expense.date, amount_cents: expense.amount_cents,
  }));
  const remove = vi.fn(() => of(undefined));
  const overview = vi.fn(() => of({ range, lines: remove.mock.calls.length ? lines.slice(1) : lines, total_cents: 12525, truck_payments: [] }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]), provideHttpClient(), provideHttpClientTesting(),
    { provide: IdentityService, useValue: { can: (key: string) => manage || key === 'finance.view' } },
    { provide: ExpenseService, useValue: {
      list: () => of({ data: [expense] }), categories: () => of([]), report: () => of({
        range, categories: [], by_schedule: [], currency: 'PHP', total_cents: 0, overhead_cents: 0, entry_count: 0,
        vatable_cents: 0, input_vat_cents: 0, non_vatable_cents: 0, attributed_cents: 0, vat_rate_bp: 1200,
      }), overview, remove,
    } },
  ] });
  const fixture = TestBed.createComponent(ExpensesPage);
  fixture.detectChanges();
  await fixture.whenStable();
  const root: HTMLElement = fixture.nativeElement;
  const actions = () => [...root.querySelectorAll<HTMLButtonElement>('tbody button')].filter(b => b.textContent.trim() === 'Archive');
  const entries = async () => {
    [...root.querySelectorAll('button')].find(b => b.textContent.trim() === 'Recorded Expenses')!.click();
    await fixture.whenStable();
  };
  return { actions, entries, remove, overview, confirm: TestBed.inject(Confirm), fixture };
}

it('archives only expense rows from Overview after confirming the Treasury reversal', async () => {
  const { actions, entries, remove, overview, confirm, fixture } = await archivePage();
  expect(actions()).toHaveLength(1);
  actions()[0].click();
  expect(confirm.options()?.body).toContain('OR-22');
  expect(confirm.options()?.body).toContain('125.25 back to Checking');
  confirm.settle(false);
  await fixture.whenStable();
  expect(remove).not.toHaveBeenCalled();
  actions()[0].click();
  confirm.settle(true);
  await fixture.whenStable();
  expect(remove).toHaveBeenCalledExactlyOnceWith('e1', 'version1');
  expect(overview).toHaveBeenCalledTimes(2);
  expect(actions()).toHaveLength(0);
  await entries();
  expect(actions()).toHaveLength(0);
});

it('shows a named archive action on Recorded Expenses', async () => {
  const { entries, actions, confirm, remove, fixture } = await archivePage();
  await entries();
  expect(actions()).toHaveLength(1);
  actions()[0].click();
  expect(confirm.options()?.confirmLabel).toBe('Archive expense');
  confirm.settle(true);
  await fixture.whenStable();
  expect(remove).toHaveBeenCalledOnce();
  expect(actions()).toHaveLength(0);
});

it('hides archive actions from viewers on both tables', async () => {
  const { actions, entries } = await archivePage(false);
  expect(actions()).toHaveLength(0);
  await entries();
  expect(actions()).toHaveLength(0);
});
