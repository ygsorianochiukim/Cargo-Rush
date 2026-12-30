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
import { PaymentDialog } from '../../shared/payment-dialog';
import { RecordDialog } from '../../shared/record-dialog';
import { PayablesPage } from './payables.page';

const previous = { start: '2026-12-05', end: '2026-12-15', label: 'Dec 5–15' };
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
  ...current, previous: previous.end, next: '2026-12-26', open: false,
  trucks: [
    { id: 'sub', plate: 'SUB-1', arrangement: 'subcontracted', owner_cents: 12500, expense_cents: 300, supplier_cents: 0, total_cents: 12800 },
    { id: 'rent', plate: 'RENT-1', arrangement: 'rented_share', owner_cents: 600, expense_cents: 0, supplier_cents: 0, total_cents: 600 },
  ],
  owner_payments: [
    owner,
    { ...owner, id: 'rent', name: 'Rental', truck_scope: 'rented_share', plates: 'RENT-1' },
    { ...owner, id: 'mixed', name: 'Mixed', truck_scope: 'mixed', state: 'processing',
      settlement: { kind: 'payout', amount_cents: 7000, occurred_on: '2027-01-19' } },
    { ...owner, id: 'done', name: 'Completed', state: 'paid' },
  ],
};

async function mount(load: (date?: string, basis?: string) => Observable<unknown>) {
  const truckPayables = vi.fn(load);
  const ownerPayables = vi.fn(() => NEVER);
  const payables = () => of({
    total_cents: 987654, in_flight_cents: 98765,
    groups: [
      { key: 'truck_owners', lines: [{ ...line(previous), overdue: true }, line(current), { ...line(current), id: 'second' }] },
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
    of(date === previous.end ? { ...report, ...previous, owner_payments: [{ ...owner, name: 'Earlier' }] } : report));
  await click('Subcontracted trucks');
  const header = page.querySelector('[aria-label="Payable categories"]')!;
  expect(header.textContent).toContain('125.00');
  expect(header.textContent).toContain('70.00');
  expect(page.textContent).not.toContain('9,876.54');
  expect(page.textContent).not.toContain('General wallet');
  expect(page.textContent).not.toContain('RENT-1');
  expect(page.textContent).not.toContain('Unscoped balance');
  expect(page.textContent).not.toContain('Overdue');
  expect(page.textContent).toContain('128.00');
  expect(page.querySelectorAll('[aria-label^="Settle "]')).toHaveLength(1);
  const select = page.querySelector('select')!;
  expect(select.options).toHaveLength(3);
  select.value = previous.end;
  select.dispatchEvent(new Event('change'));
  await stable();
  expect(truckPayables).toHaveBeenLastCalledWith(previous.end, 'owner');
  expect(page.textContent).not.toContain('Completed');
  expect(page.textContent).toContain('Overdue');
  expect(page.querySelector('[aria-label="Settle Earlier · Dec 5–15"]')).toBeTruthy();
  await click('Settle');
  expect(ownerPayables).toHaveBeenCalledExactlyOnceWith({ from: previous.start, to: previous.end, trucker: 'owner' });
});

it('drops stale actions while switching dates and keeps open or failed periods unpayable', async () => {
  const pending = new Subject<unknown>();
  const { page, click, stable } = await mount(date => date === previous.end ? pending : of(report));
  await click('Subcontracted trucks');
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await stable();
  expect(page.textContent).toContain('Loading truck payables');
  expect(page.querySelector('[aria-label^="Settle "]')).toBeNull();
  pending.next({ ...report, ...previous, open: true, owner_payments: [{ ...owner, state: 'open' }] });
  await stable();
  expect(page.textContent).toContain('Cutoff still running');
  expect(page.querySelector('[aria-label^="Settle "]')).toBeNull();
  pending.error(new Error('unavailable'));
  await stable();
  expect(page.textContent).toContain('Could not load truck payables');
  expect(page.querySelector('tbody')).toBeNull();
  await click('Trucker wallets');
  expect(page.textContent).toContain('General wallet');
});

it('uses owner billing even when the rental tab is on payroll', async () => {
  const { page, click, stable, truckPayables } = await mount(() => of(report));
  const calendar = page.querySelector('select')!;
  calendar.value = 'payroll';
  calendar.dispatchEvent(new Event('change'));
  await stable();
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'payroll');
  await click('Subcontracted trucks');
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'owner');
  await click('Rented trucks');
  expect(truckPayables).toHaveBeenLastCalledWith(undefined, 'payroll');
});
