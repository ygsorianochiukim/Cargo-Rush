import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { PayrollService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { CrewDeductionsPage } from './crew-deductions.page';

it.each([
  ['cash-advance', 'cash_advance', 'Advance record', 'Loan record'],
  ['loans', 'loan', 'Loan record', 'Advance record'],
])('shows only %s entries and records the amount for the selected cutoff', async (path, kind, visible, hidden) => {
  const write = vi.fn(() => of({}));
  const writeAdvance = vi.fn(() => of({}));
  const issue = vi.fn(() => of({}));
  const deductions = vi.fn(() => of([
    {
      id: 'advance', kind: 'cash_advance', note: 'Advance record', amount_cents: 1025,
      employee: { first_name: 'Office', last_name: 'Staff', position: 'Dispatcher' },
    },
    { id: 'loan', kind: 'loan', note: 'Loan record', amount_cents: 1200, loan_term: 3, installment_number: 2 },
  ]));
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path, component: CrewDeductionsPage, data: { kind } }]),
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
      recordCashAdvance: writeAdvance,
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

  const person = element.querySelector<HTMLSelectElement>('select[name="employee"]')!;
  const isAdvance = kind === 'cash_advance';
  expect(person.textContent?.includes('Office Staff')).toBe(isAdvance);
  expect(person.textContent).toContain('Crew Member');
  expect(Array.from(element.querySelectorAll('thead th')).some((header) => header.textContent?.trim() === 'Position')).toBe(isAdvance);
  if (isAdvance) {
    const office = person.querySelector('option[value="office-id"]')!;
    expect(person.classList.contains('cash-advance-picker')).toBe(true);
    expect(office.querySelector('.employee-option-name')?.textContent).toBe('Office Staff · EMP-002');
    expect(office.querySelector('.employee-option-position')?.textContent).toBe('Dispatcher');
    expect(element.querySelector('tbody')?.textContent).toContain('Dispatcher');
  }
  person.value = isAdvance ? 'office-id' : 'crew-id';
  person.dispatchEvent(new Event('change'));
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

  const details = { amount_cents: 2575, from: '2026-09-01', to: '2026-09-15', note: null };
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
