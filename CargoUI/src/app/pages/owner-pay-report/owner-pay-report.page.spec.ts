import { TestBed } from '@angular/core/testing';
import { EMPTY, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { TruckerService } from '../../services/trucker/trucker.service';
import { fmt } from '../../shared/format';
import { RecordDialog } from '../../shared/record-dialog';
import { OwnerPayReportPage } from './owner-pay-report.page';

const empty = {
  start: '2027-01-06', end: '2027-01-15', due_on: '2027-02-09', label: '6–15 Jan 2027',
  state: 'open', runs: [], runs_count: 0, costs: [], gross_cents: 0, commission_cents: 0,
  share_cents: 0, costs_cents: 0, net_cents: 0, paid_elsewhere_cents: 0, settlement: null,
};
const fuel = {
  ...empty, start: '2026-12-26', end: '2027-01-05', label: '26 Dec 2026–5 Jan 2027',
  fuel_cents: 250000, costs_cents: 250000, net_cents: -250000,
  costs: [{ kind: 'fuel', source: 'fill', receipt_no: 'OR-123', litres: 35, cents: 250000 }],
};
const run = {
  ...empty, start: '2026-12-16', end: '2026-12-25', label: '16–25 Dec 2026', state: 'unpaid',
  runs_count: 1, gross_cents: 1000000, commission_cents: 120000, share_cents: 880000, net_cents: 880000,
  runs: [{ id: 'trip', reference: 'CR-100', zone: 'D', counted: true, fleet_keeps_bp: 1200 }],
};
const owner = {
  id: 'one', name: 'First owner', plates: ['AB-101'], phone: '1234',
  trucks: [{ id: 'truck', plate: 'AB-101', owner_keeps_bp: 8800, fleet_keeps_bp: 1200 }],
  billing_email: 'first@example.com', cutoffs: [empty, fuel, run],
  totals: { runs: 1, gross_cents: 1000000, commission_cents: 120000, share_cents: 880000,
    costs_cents: 250000, net_cents: 630000, unpaid_cents: 880000 },
};

function mount(canEdit = true) {
  const edit = vi.fn();
  const ownerHistory = vi.fn(() => of([]));
  const ownerPayables = vi.fn(() => of({
    calendar: 'Billing schedule',
    owners: [owner, { ...owner, id: 'two', name: 'Second owner', plates: ['CD-202'], cutoffs: [empty] }],
  }));
  TestBed.configureTestingModule({ providers: [
    { provide: FinanceService, useValue: { ownerPayables, ownerHistory } },
    { provide: IdentityService, useValue: { can: () => canEdit } },
    { provide: TruckerService, useValue: {} },
    { provide: RecordDialog, useValue: { savedFor: () => EMPTY, edit } },
  ] });
  const fixture = TestBed.createComponent(OwnerPayReportPage);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const click = (selector: string) => {
    page.querySelector<HTMLElement>(selector)!.click();
    fixture.detectChanges();
  };
  const input = (selector: string, value: string, event: string) => {
    const field = page.querySelector<HTMLInputElement>(selector)!;
    field.value = value;
    field.dispatchEvent(new Event(event));
    fixture.detectChanges();
  };
  return { page, click, input, ownerHistory, ownerPayables, edit };
}

it('shows active periods collapsed and keeps fuel-only charges and receipts accessible', () => {
  const { page, click } = mount();
  expect(page.textContent).not.toContain(empty.label);
  expect(page.querySelectorAll('.cutoff[aria-expanded="false"]')).toHaveLength(2);
  expect(page.querySelector('.net')?.textContent).toContain('−' + fmt.pesos(250000));
  expect(page.querySelector('.totals')?.textContent).toContain(fmt.pesos(630000));
  expect(page.querySelector('.totals div:last-child dd')?.textContent).toContain(fmt.pesos(880000));
  click('.cutoff');
  expect(page.textContent).toContain('Receipt OR-123');
  expect(page.textContent).toContain('Download statement PDF');
  click('input[type=checkbox]');
  expect(page.textContent).toContain(empty.label);
  expect(page.textContent).toContain('Receipt OR-123');
  click('article:last-child button');
  expect(page.textContent).toContain('CR-100');
  expect(page.querySelector('article:last-child tbody td:nth-child(4)')?.textContent?.trim()).toBe('D');
  click('input[type=checkbox]');
  expect(page.textContent).not.toContain(empty.label);
  expect(page.querySelectorAll('.cutoff[aria-expanded="true"]')).toHaveLength(2);
});

it('filters by plate, changes owners and scopes transaction history to the selected owner', () => {
  const { page, click, input, ownerHistory } = mount();
  click('.cutoff');
  input('input[type=search]', 'cd-202', 'input');
  expect(page.querySelectorAll('.owner')).toHaveLength(1);
  click('.owner');
  expect(page.querySelector('.statement h2')?.textContent).toContain('Second owner');
  expect(page.textContent).toContain('No activity in this range');
  expect(page.textContent).not.toContain('OR-123');
  click('.view:last-child');
  expect(ownerHistory).toHaveBeenCalledWith('two');
});

it('keeps contact details and permission-controlled email editing behind the details button', () => {
  const { page, click, edit } = mount();
  expect(page.textContent).not.toContain(owner.billing_email);
  click('.statement button');
  expect(page.textContent).toContain(owner.billing_email);
  expect(page.textContent).toContain('Billing schedule');
  click('.statement section:first-child button:not([aria-expanded])');
  expect(edit).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ id: 'one' }));
});

it('respects read-only access and resets expanded periods when changing months', () => {
  const { page, click, input, ownerPayables } = mount(false);
  click('.statement button');
  expect(page.textContent).not.toContain('Edit emails');
  click('.cutoff');
  input('.months label:first-child input', '2028-02', 'change');
  input('.months label:last-child input', '2028-02', 'change');
  expect(ownerPayables).toHaveBeenLastCalledWith({ from: '2028-02-01', to: '2028-02-29' });
  expect(page.querySelector('.breakdown')).toBeNull();
});
