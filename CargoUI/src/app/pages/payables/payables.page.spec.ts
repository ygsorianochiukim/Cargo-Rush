import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { NEVER, Observable, Subject, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { BillingService } from '../../services/billing/billing.service';
import { ExpenseService } from '../../services/expense/expense.service';
import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { SupplierService } from '../../services/supplier/supplier.service';
import { TripService } from '../../services/trip/trip.service';
import { fmt } from '../../shared/format';
import { PaymentDialog } from '../../shared/payment-dialog';
import { RecordDialog } from '../../shared/record-dialog';
import { PayablesPage } from './payables.page';

const historical = { start: '2026-11-26', end: '2026-12-05', label: 'Nov 26–Dec 5' };
const previous = { start: '2026-12-06', end: '2026-12-15', label: 'Dec 6–15' };
const current = { start: '2026-12-16', end: '2026-12-25', label: 'Dec 16–25' };
const line = (period: typeof current) => ({
  id: 'owner-' + period.end, trucker_id: 'owner', name: 'Unscoped balance', truck_scope: 'subcontracted',
  period_start: period.start, period_end: period.end, period_label: period.label, amount_cents: 987654,
  settle_at: '/payables/owners', detail: 'All periods',
});
const owner = {
  id: 'owner', name: 'Hauler', truck_scope: 'subcontracted', plates: 'SUB-1',
  state: 'unpaid', net_cents: 12500, due_on: '2027-01-19', settlement: null,
};
const report = {
  ...current, minimum: previous.start, previous: previous.end, next: '2026-12-26', open: false, billing_on: owner.due_on,
  trucks: [
    { id: 'sub', plate: 'SUB-1', arrangement: 'subcontracted', owner_cents: 12500, expense_cents: 300, supplier_cents: 0, total_cents: 12800 },
    { id: 'rent', plate: 'RENT-1', arrangement: 'rented_share', owner_cents: 600, expense_cents: 0, supplier_cents: 0, total_cents: 600 },
  ],
  owner_payments: [
    owner,
    { ...owner, id: 'rent', name: 'Rental', truck_scope: 'rented_share', plates: 'RENT-1' },
    { ...owner, id: 'mixed', name: 'Mixed', truck_scope: 'mixed', state: 'processing',
      settlement: { kind: 'payout', amount_cents: 7000, occurred_on: '2027-01-19' } },
    { ...owner, id: 'done', name: 'Completed', state: 'paid',
      settlement: { kind: 'payout', amount_cents: 12500, occurred_on: '2027-01-20' } },
  ],
};

async function mount(load: (date?: string, basis?: string) => Observable<unknown>) {
  const truckPayables = vi.fn(load);
  const ownerPayables = vi.fn(() => NEVER);
  const payables = () => of({
    total_cents: 987654, in_flight_cents: 98765,
    groups: [
      { key: 'truck_owners', lines: [line(historical), { ...line(previous), overdue: true }, line(current), { ...line(current), id: 'second' }] },
      { key: 'truckers', label: 'Truckers', lines: [{ id: 'wallet', name: 'General wallet', amount_cents: 2100 }] },
    ],
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: FinanceService, useValue: { truckPayables, payables, ownerPayables } },
    { provide: BillingService, useValue: {} },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: ExpenseService, useValue: { categories: () => of([]) } },
    { provide: TripService, useValue: { list: () => of({ data: [] }) } },
    { provide: SupplierService, useValue: { options: () => of([]) } },
    { provide: RecordDialog, useValue: { savedFor: () => NEVER } },
    { provide: PaymentDialog, useValue: { recorded: NEVER } },
  ] });
  const fixture = TestBed.createComponent(PayablesPage);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const stable = () => fixture.whenStable();
  const click = async (label: string) => {
    Array.from(page.querySelectorAll('button')).find(button => button.textContent?.trim() === label)!.click();
    await stable();
  };
  await stable();
  return { page, stable, click, truckPayables, ownerPayables };
}

it('keeps subcontractor totals, payment details and settlement on the selected owner cutoff', async () => {
  const { page, click, stable, truckPayables, ownerPayables } = await mount(date =>
    of(date === previous.end ? { ...report, ...previous, previous: null, next: current.start, billing_on: '2027-01-09',
      owner_payments: [{ ...owner, name: 'Earlier', due_on: '2027-01-09' }] } : report));
  await click('Subcontracted trucks');
  const header = page.querySelector('[aria-label="Payable categories"]')!;
  expect(header.textContent).toContain('125.00');
  expect(header.textContent).toContain('70.00');
  expect(page.textContent).not.toContain('9,876.54');
  expect(page.textContent).not.toContain('General wallet');
  expect(page.textContent).not.toContain('RENT-1');
  expect(page.textContent).not.toContain('Unscoped balance');
  expect(page.textContent).not.toContain('Overdue');
  expect(page.querySelectorAll('table')).toHaveLength(1);
  expect(page.querySelector('app-table-pager')).toBeNull();
  expect(page.textContent).not.toContain('128.00');
  expect(page.querySelector('dl')?.textContent).toContain(current.label);
  expect(page.querySelector('dl')?.textContent).toContain(fmt.date(owner.due_on));
  expect(page.textContent?.split(current.label)).toHaveLength(2);
  const table = page.querySelector<HTMLTableElement>('[aria-label="Owner payments for the selected cutoff"]')!;
  expect(Array.from(table.rows[0].cells, cell => cell.textContent?.trim()))
    .toEqual(['Owner', 'Net amount', 'Status', 'Actions']);
  expect(table.rows[1].textContent).toContain(owner.plates);
  expect(table.rows[1].textContent).not.toContain('Paid on');
  expect(table.rows[2].textContent).not.toContain('Paid on');
  expect(table.rows[2].textContent).toContain('Sent ' + fmt.date('2027-01-19'));
  expect(table.rows[3].textContent).toContain('Paid on ' + fmt.date('2027-01-20'));
  expect(page.querySelectorAll('[aria-label^="Review bill for "]')).toHaveLength(1);
  const breakdown = page.querySelector<HTMLButtonElement>('button[aria-expanded]')!;
  expect(breakdown.textContent).toContain('₱3.00');
  breakdown.click();
  await stable();
  expect(breakdown.getAttribute('aria-expanded')).toBe('true');
  expect(page.textContent).toContain('128.00');
  expect(page.textContent).not.toContain('RENT-1');
  const select = page.querySelector<HTMLSelectElement>('select[aria-label="Outstanding cutoffs"]')!;
  expect(select.options).toHaveLength(2);
  expect(select.textContent).not.toContain(current.label);
  expect(select.textContent).not.toContain(historical.label);
  select.value = previous.end;
  select.dispatchEvent(new Event('change'));
  await stable();
  expect(truckPayables).toHaveBeenLastCalledWith(previous.end, 'subcontracted');
  expect(page.querySelector<HTMLInputElement>('input[type=date]')!.min).toBe(previous.start);
  expect(page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.disabled).toBe(true);
  expect(page.textContent).not.toContain('Completed');
  expect(page.querySelectorAll('table')).toHaveLength(1);
  expect(page.querySelector('dl')?.textContent).toContain(fmt.date('2027-01-09'));
  expect(page.textContent).toContain('Overdue');
  expect(page.querySelector('[aria-label="Review bill for Earlier · Dec 6–15"]')).toBeTruthy();
  await click('Review bill');
  expect(ownerPayables).toHaveBeenCalledExactlyOnceWith({ from: previous.start, to: previous.end, trucker: 'owner' });
});

it('keeps pagination for a long owner list and separates wallet charges from unpaid amounts', async () => {
  const owners = Array.from({ length: 11 }, (_, i) => ({ ...owner, id: String(i), name: 'Owner ' + i }));
  owners[0].net_cents = -240000;
  const { page, click, stable } = await mount(() => of({ ...report, owner_payments: owners }));
  await click('Subcontracted trucks');
  expect(page.textContent).toContain('Costs exceed share');
  expect(page.querySelector('[aria-label="Payable categories"]')?.textContent).toContain('₱1,250.00');
  expect(page.querySelectorAll('tbody tr')).toHaveLength(10);
  page.querySelector<HTMLButtonElement>('[aria-label="Next page"]')!.click();
  await stable();
  expect(page.querySelector('tbody')?.textContent).toContain('Owner 10');
});

it('drops stale actions while switching dates and keeps open or failed periods unpayable', async () => {
  const pending = new Subject<unknown>();
  const { page, click, stable } = await mount(date => date === previous.end ? pending : of(report));
  await click('Subcontracted trucks');
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await stable();
  expect(page.textContent).toContain('Loading truck payables');
  expect(page.querySelector('[aria-label^="Review bill for "]')).toBeNull();
  pending.next({ ...report, ...previous, open: true, owner_payments: [{ ...owner, state: 'open' }] });
  await stable();
  expect(page.textContent).toContain('Cutoff still running');
  expect(page.querySelector('[aria-label^="Review bill for "]')).toBeNull();
  pending.error(new Error('unavailable'));
  await stable();
  expect(page.textContent).toContain('Could not load truck payables');
  expect(page.querySelector('tbody')).toBeNull();
  await click('Trucker wallets');
  expect(page.textContent).toContain('General wallet');
});

it('limits earlier rental dates and manual entries only on the subcontracted tab', async () => {
  const { page, click, stable, truckPayables } = await mount((date, basis) => {
    if (basis !== 'subcontracted') return of({ ...report, ...historical, minimum: null });
    return of(date === current.start ? report : { ...report, ...previous, previous: null, next: current.start });
  });
  const input = page.querySelector<HTMLInputElement>('input[type=date]')!;
  const enterDate = async (value: string) => {
    input.value = value;
    input.dispatchEvent(new Event('change'));
    await stable();
  };
  await enterDate(historical.start);
  expect(input.min).toBe('');
  await click('Subcontracted trucks');
  expect(input.value).toBe(previous.start);
  await enterDate(historical.end);
  expect(input.value).toBe(previous.start);
  expect(truckPayables).toHaveBeenLastCalledWith(previous.start, 'subcontracted');
  page.querySelector<HTMLButtonElement>('[aria-label="Next cutoff"]')!.click();
  await stable();
  expect(truckPayables).toHaveBeenLastCalledWith(current.start, 'subcontracted');
  expect(input.value).toBe(current.start);
});

it('uses owner billing even when the rental tab is on payroll', async () => {
  const { page, click, stable, truckPayables } = await mount(() => of(report));
  const calendar = page.querySelector('select')!;
  calendar.value = 'payroll';
  calendar.dispatchEvent(new Event('change'));
  await stable();
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'payroll');
  await click('Subcontracted trucks');
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'subcontracted');
  await click('Rented trucks');
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'payroll');
});
