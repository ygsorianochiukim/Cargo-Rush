import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { PayrollService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { CrewDeductionsPage } from './crew-deductions.page';

it.each([
  ['cash-advance', 'cash_advance', 'Advance record', 'Loan record'],
  ['loans', 'loan', 'Loan record', 'Advance record'],
])('shows only %s entries and records the amount for the selected cutoff', async (path, kind, visible, hidden) => {
  const disburse = vi.fn(() => of(undefined));
  const write = vi.fn(() => of({}));
  const writeAdvance = vi.fn(() => of({}));
  const issue = vi.fn(() => of({}));
  const deductions = vi.fn(() => of([
    {
      id: 'advance', kind: 'cash_advance', note: 'Advance record', amount_cents: 1025,
      disbursement: { funding_source: 'cash_on_hand', budget_subcategory: 'Operational' },
      employee: { first_name: 'Office', last_name: 'Staff', position: 'Dispatcher' },
    },
    { id: 'loan', kind: 'loan', note: 'Loan record', amount_cents: 1200, loan_term: 3, installment_number: 2 },
  ]));
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path, component: CrewDeductionsPage, data: { kind } }]),
    { provide: ApiService, useValue: { get: () => of({ cash_on_hand: ['Operational', 'Loans'], savings: ['Reserve'] }) } },
    { provide: IdentityService, useValue: { has: () => true } },
    { provide: PayrollService, useValue: {
      deductionSettings: () => of({
        loan_max_cutoffs: 12, loan_max_amount_cents: 50_000, cash_advance_max_amount_cents: 20_000,
        apply_crew_cash_advances: false, loan_rates: [{ term: 3, rate_bp: 200 }],
      }),
      periods: () => of({
        data: [{ start: '2026-09-01', end: '2026-09-15', suggested: true }],
        meta: { month: '2026-09' },
      }),
      cashAdvanceEmployees: () => of([
        { employee_id: 'office-id', name: 'Office Staff', employee_no: 'EMP-002', role_label: 'Dispatcher' },
        { employee_id: 'crew-id', name: 'Crew Member', employee_no: 'EMP-001', role_label: 'Driver' },
      ]),
      cashAdvances: deductions,
      loans: deductions,
      loanRequests: () => of([{
        id: 'line', run_id: 'run', name: 'Sample Helper', reference: 'CP-1', principal_cents: 30000,
        mart_cents: 1000, status: issue.mock.calls.length ? 'issued' : 'pending', total_cents: 30900,
        installments: [{ end: '2026-09-30', amount_cents: 30900, remaining_cents: 30900 }],
      }]),
      requestCrewTerms: issue,
      fundRequests: () => of([{ id: 'pending', employee: { first_name: 'Pending', last_name: 'Recipient' },
        kind, amount_cents: 1000, status: 'pending' }, ...(disburse.mock.calls.length ? [] : [{
        id: 'approved', employee: { first_name: 'Approved', last_name: 'Recipient' },
        kind, amount_cents: 2500, status: 'approved',
      }])]),
      disburseFunds: disburse,
      requestFunds: kind === 'cash_advance' ? writeAdvance : write,
    } },
    { provide: CrewPayReportService, useValue: {
      roster: () => of([{ employee_id: 'crew-id', name: 'Crew Member', employee_no: 'EMP-001' }]),
      deductions,
      addDeduction: write,
    } },
  ] });
  const harness = await RouterTestingHarness.create('/' + path);
  await harness.fixture.whenStable();
  const element = harness.routeNativeElement!;
  expect(element.textContent).toContain(visible);
  expect(element.textContent).not.toContain(hidden);

  const queueButton = () => Array.from(element.querySelectorAll('button')).find(button => button.textContent.includes('Cash Advance Disburse'));
  if (kind === 'cash_advance') {
    expect(element.textContent).toContain('Cash on Hand · Operational');
    expect(element.textContent).not.toContain('Payroll Cutoff');
    expect(element.textContent).not.toContain('Approved Recipient');
    expect(element.querySelector('app-search-picker')).toBeNull();
    expect(queueButton()?.textContent.trim()).toMatch(/Disburse\s+1$/);
    Array.from(element.querySelectorAll('button')).find(button => button.textContent.trim() === 'Cash Advance Requests')!.click();
    await harness.fixture.whenStable();
    expect(element.textContent).toContain('Pending Recipient');
    expect(element.textContent).not.toContain('Approved Recipient');
    expect(Array.from(element.querySelectorAll('button')).some(button => button.textContent.trim() === 'Disburse')).toBe(false);
    queueButton()!.click();
    await harness.fixture.whenStable();
    const queue = element.querySelector('table[aria-label="Cash advances ready to disburse"]')!;
    expect(Array.from(queue.querySelectorAll('th[scope="col"]'), th => th.textContent.trim()))
      .toEqual(['Employee', 'Approval Status', 'Amount', 'Action']);
    expect(queue.querySelector('th[scope="row"]')?.textContent.trim()).toBe('Approved Recipient');
    expect(element.textContent).not.toContain('Pending Recipient');
    expect(element.textContent).toContain('Approved Recipient');
    expect(disburse).not.toHaveBeenCalled();
  }
  Array.from(element.querySelectorAll('button')).find(button => button.textContent.trim() === 'Disburse')!.click();
  await harness.fixture.whenStable();
  const dialog = element.querySelector('[role="dialog"]')!;
  expect(dialog.textContent).toContain('Approved Recipient');
  expect(disburse).not.toHaveBeenCalled();
  const reference = dialog.querySelector<HTMLInputElement>('input[maxlength="120"]')!;
  reference.value = 'PAY-10';
  reference.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  const source = dialog.querySelector<HTMLSelectElement>('select')!;
  expect(dialog.querySelector('app-budget-subcategory')).toBeNull();
  const funding_source = kind === 'loan' ? 'cash_on_hand' : 'coop';
  const budget_subcategory = kind === 'loan' ? 'Loans' : 'Cash Advance';
  if (kind === 'cash_advance') {
    expect(source).toBeNull();
    expect(dialog.textContent).toContain('COOP');
  } else {
    source.value = funding_source;
    source.dispatchEvent(new Event('change'));
    await harness.fixture.whenStable();
    const category = dialog.querySelector<HTMLSelectElement>('app-budget-subcategory select')!;
    expect(category.textContent).not.toContain('Reserve');
    expect(dialog.querySelector<HTMLButtonElement>('button.bg-cr-blue')!.disabled).toBe(true);
    category.value = budget_subcategory;
    category.dispatchEvent(new Event('change'));
    await harness.fixture.whenStable();
    expect(dialog.textContent).toContain('Cash on Hand · ' + budget_subcategory);
  }
  Array.from(dialog.querySelectorAll('button')).find(button => button.textContent.trim() === 'Confirm disbursement')!.click();
  await harness.fixture.whenStable();
  expect(disburse).toHaveBeenCalledExactlyOnceWith('approved', '2026-09-01', '2026-09-15',
    { payment_reference: 'PAY-10', funding_source, budget_subcategory });
  if (kind === 'cash_advance') {
    expect(queueButton()?.disabled).toBe(true);
    expect(queueButton()?.textContent.trim()).toMatch(/Disburse\s+0$/);
    expect(element.textContent).not.toContain('Pending Recipient');
    const action = (text: string) => Array.from(element.querySelectorAll('button')).find(button => button.textContent.trim() === text)!;
    action('Cash Advance Requests').click();
    await harness.fixture.whenStable();
    expect(element.textContent).toContain('Pending Recipient');
    action('Cash Advance Requests').click();
    await harness.fixture.whenStable();
    expect(element.textContent).not.toContain('Pending Recipient');
    action('Request Cash Advance').click();
    await harness.fixture.whenStable();
  }
  const isAdvance = kind === 'cash_advance';
  const picker = element.querySelector('app-search-picker')!;
  const search = picker.querySelector('input')!;
  search.dispatchEvent(new Event('focus'));
  await harness.fixture.whenStable();
  expect(picker.textContent?.includes('Office Staff')).toBe(isAdvance);
  expect(picker.textContent).toContain('Crew Member');
  search.value = isAdvance ? 'dispatcher 002' : 'member 001';
  search.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  const matches = picker.querySelectorAll('li button');
  expect(matches.length).toBe(1);
  expect(matches[0].textContent).toContain(isAdvance ? 'Office Staff' : 'Crew Member');
  search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true }));
  await harness.fixture.whenStable();
  expect(search.value).toContain(isAdvance ? 'EMP-002' : 'EMP-001');
  expect(picker.querySelector('ul')).toBeNull();
  search.dispatchEvent(new Event('click'));
  await harness.fixture.whenStable();
  expect(search.value).toBe('');
  search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
  await harness.fixture.whenStable();
  expect(search.value).toContain(isAdvance ? 'Office Staff' : 'Crew Member');
  const amount = element.querySelector<HTMLInputElement>('input[name="amount"]')!;
  amount.value = '25.75';
  amount.dispatchEvent(new Event('input'));
  const term = element.querySelector<HTMLInputElement>('input[name="loanTerm"]');
  if (isAdvance) {
    expect(term).toBeNull();
  } else {
    expect(element.querySelector('tbody')?.textContent).toContain('2 of 3');
    expect(term?.value).toBe('1');
    term!.value = '3';
    term!.dispatchEvent(new Event('input'));
    await harness.fixture.whenStable();
    expect(element.textContent).toContain('₱8.75–₱9.11 per cutoff');
    expect(element.textContent).toContain('₱1.03 interest · ₱26.78 total repayment');
  }
  element.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();

  const details = { amount_cents: 2575, kind, note: null };
  if (isAdvance) {
    expect(writeAdvance).toHaveBeenCalledExactlyOnceWith('office-id', details);
    expect(write).not.toHaveBeenCalled();
  } else {
    expect(write).toHaveBeenCalledExactlyOnceWith('crew-id', { ...details, kind, loan_term: 3, expected_rate_bp: 200 });
    expect(writeAdvance).not.toHaveBeenCalled();
  }
  expect(deductions).toHaveBeenLastCalledWith('2026-09-01', '2026-09-15');
  expect(amount.value).toBe('');
  if (!isAdvance) {
    const cutoffs = element.querySelector<HTMLInputElement>('input[type="number"]:not([name])')!;
    cutoffs.value = '1';
    cutoffs.dispatchEvent(new Event('input'));
    await harness.fixture.whenStable();
    Array.from(element.querySelectorAll('button')).find(button => button.textContent.includes('issue loan'))!.click();
    await harness.fixture.whenStable();
    expect(issue).toHaveBeenCalledExactlyOnceWith('run', 'line', { term: 1, principal_cents: 30000 });
    expect(element.textContent).toContain('Sample Helper');
    expect(element.textContent).toContain('Active');
    expect(element.textContent).toContain('2026-09-30');
  }
});
