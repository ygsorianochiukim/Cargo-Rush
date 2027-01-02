import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { FinanceService } from '../../services/finance/finance.service';
import { ApiService } from '../../services/shared/api.service';
import { fmt } from '../../shared/format';
import { OwnerCutoffDialog } from './owner-cutoff-dialog';

const bill = {
  start: '2026-12-06', end: '2026-12-15', label: '6–15 Dec 2026', due_on: '2027-01-09',
  state: 'unpaid', gross_cents: 100000, commission_cents: 12000, share_cents: 88000,
  costs_cents: 3000, net_cents: 85000, runs_count: 1,
  runs: [{ id: 'run', reference: 'CR-001', plate: 'SUB-1', counted: true, fleet_keeps_bp: 1200,
    gross_cents: 100000, commission_cents: 12000, share_cents: 88000 }],
  costs: [{ label: 'Diesel', source: 'fill', receipt_no: 'OR-4321', kind: 'fuel', cents: 3000, litres: null }], fuel_cents: 3000,
};

async function mount(cutoff = bill, ownerId = 'owner') {
  const settle = vi.fn(() => of({ id: 'payment', kind: 'payout' }));
  TestBed.configureTestingModule({ providers: [
    { provide: FinanceService, useValue: {
      ownerPayables: () => of({ owners: [{ id: ownerId, cutoffs: [cutoff] }] }),
      settleOwnerCutoff: settle,
    } },
    { provide: ApiService, useValue: { get: () => of({ checking: ['Operational'] }) } },
  ] });
  const fixture = TestBed.createComponent(OwnerCutoffDialog);
  fixture.componentRef.setInput('line', {
    name: 'Hauler', trucker_id: 'owner', period_start: bill.start, period_end: bill.end, period_label: bill.label,
  });
  fixture.detectChanges();
  await Promise.resolve();
  await fixture.whenStable();
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const button = (label: string) => Array.from(page.querySelectorAll('button'))
    .find(item => item.textContent?.trim() === label)!;
  const click = (label: string) => {
    button(label).click();
    fixture.detectChanges();
  };
  const select = (selector: string, value: string) => {
    const input = page.querySelector<HTMLSelectElement>(selector)!;
    input.value = value;
    input.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  };
  return { page, button, click, select, settle };
}

it('reviews the statement before entering payment details and settles only the reviewed cutoff', async () => {
  const { page, button, click, select, settle } = await mount();
  const summary = 'Billing period ' + bill.label + ' · Billing date ' + fmt.date(bill.due_on);
  expect(page.textContent).toContain(summary);
  expect(page.textContent).toContain('CR-001');
  expect(page.textContent).toContain('Fuel Expense');
  expect(page.textContent).toContain('Receipt OR-4321');
  expect(page.textContent).toContain('Download statement PDF');
  expect(page.querySelector('input[type=date]')).toBeNull();
  click('Continue to payment');
  expect(page.textContent).toContain(summary);
  expect(button('Settle ₱850.00').disabled).toBe(true);
  click('Back to billing');
  expect(page.textContent).toContain('CR-001');
  click('Continue to payment');
  select('app-cash-flow-source-field select', 'checking');
  select('app-budget-subcategory select', 'Operational');
  expect(settle).not.toHaveBeenCalled();
  click('Settle ₱850.00');
  expect(settle).toHaveBeenCalledExactlyOnceWith('owner', expect.objectContaining({
    start: bill.start, end: bill.end, funding_source: 'checking', budget_subcategory: 'Operational',
  }));
});

it('keeps wallet charges separate from payouts', async () => {
  const { page, click, settle } = await mount({ ...bill, costs_cents: 328000, net_cents: -240000 });
  click('Review wallet charge');
  expect(page.textContent).toContain('No payment will be sent');
  expect(page.textContent).not.toContain('Payment method');
  expect(page.querySelector('app-cash-flow-source-field')).toBeNull();
  expect(settle).not.toHaveBeenCalled();
});

it('does not offer payment when a statement belongs to a different owner', async () => {
  const { page, settle } = await mount(bill, 'another-owner');
  expect(page.querySelector('[role=alert]')?.textContent).toContain('no longer on the statement');
  expect(page.textContent).not.toContain('Continue to payment');
  expect(page.textContent).not.toContain('CR-001');
  expect(settle).not.toHaveBeenCalled();
});
