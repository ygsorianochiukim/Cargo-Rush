import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of, throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { PayrollService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { CrewTripsPage } from './crew-trips.page';

it('shows totals per person and opens their trips in the selected cutoff', async () => {
  const tripFor = (from: string) => ({
    id: from, on: from, reference: 'TRIP-01', origin: 'CDO', destination: 'Manolo',
    plate: 'TEST-001', driver: { id: 'driver', name: 'Rosa Driver', salary_cents: 150_000 },
    helpers: [{ id: 'helper', name: 'Paolo Helper', salary_cents: 45_001 }],
  });
  const trips = vi.fn((from: string) => of([
    tripFor(from),
    { ...tripFor(from), id: from + '-second', reference: 'TRIP-02',
      helpers: [{ id: 'helper', name: 'Paolo Helper', salary_cents: null }] },
  ]));
  const salaries = vi.fn((from: string) => of([{
    active_employee: true, crew_roles: ['driver'], driver_id: 'zero', employee_id: 'zero',
    name: 'No Salary', role_label: 'Driver', recorded_cents: 0, trip_pay_cents: 0, trips: [],
  }, {
    active_employee: true, crew_roles: ['driver', 'helper'], recorded_cents: 180_000,
    driver_id: 'both', employee_id: 'both-employee', name: 'Sam Cruz', role_label: 'Driver', trip_pay_cents: 180_000,
    trips: [
      { ...tripFor(from), id: 'drive', seat: 'driver', salary_cents: 120_000, pay_cents: 120_000 },
      { ...tripFor(from), id: 'assist', seat: 'helper', salary_cents: 60_000, pay_cents: 60_000 },
    ],
  }, {
    active_employee: true, crew_roles: ['driver', 'helper'], recorded_cents: 300_000,
    driver_id: 'driver', employee_id: 'dual', name: 'Rosa Driver', role_label: 'Driver', trip_pay_cents: 300_000,
    trips: [{ ...tripFor(from), seat: 'driver', salary_cents: 300_000, pay_cents: 300_000 }],
  }, {
    active_employee: false, crew_roles: ['driver'], employee_id: 'inactive', name: 'Inactive Driver', trips: [],
  }, {
    active_employee: true, crew_roles: ['helper'], recorded_cents: 45_001,
    driver_id: 'helper', employee_id: 'employee', name: 'Paolo Helper', role_label: 'Helper', trip_pay_cents: 95_001, trips: [
      { ...tripFor(from), seat: 'helper', salary_cents: 45_001, pay_cents: 45_001 },
      { ...tripFor(from), id: from + '-second', reference: 'TRIP-02', seat: 'helper', salary_cents: null, pay_cents: 50_000 },
    ],
    mart: from === '2026-09-01'
      ? { cutoff_balance_cents: 0, later_balance_cents: 0, deduction_cents: 10_000 }
      : { cutoff_balance_cents: 0, later_balance_cents: 32_300, deduction_cents: 0 },
    scheduled_debt_due_cents: from === '2026-09-16' ? 50_000 : 0,
  }]));
  const deductions = vi.fn((from: string) => of(from === '2026-09-01'
    ? [{ id: 'advance', employee_id: 'employee', kind: 'cash_advance', amount_cents: 20_000, note: 'Fuel stop' }]
    : []));
  const addDeduction = vi.fn(() => of({}));
  const create = vi.fn(() => of({ id: 'new-draft' }));
  const pdf = vi.fn(() => throwError(() => ({ status: 422 })));
  const list = vi.fn(({ from }) => of({
    data: from === '2026-09-01' ? [{
      id: 'crew-run', period_start: from, period_end: '2026-09-15',
      reference: 'CP-001', status: 'draft', pay_date: '2026-09-18',
      lines: [
        { employee_id: 'zero', basic_cents: 0 },
        { employee_id: 'both-employee', basic_cents: 180_000, store_deduction_cents: 0 },
        { employee_id: 'dual', basic_cents: 300_000, store_deduction_cents: 0 },
        { employee_id: 'employee', basic_cents: 95_001, store_deduction_cents: 10_000, debt_carried_forward_cents: 5_000,
        gross_cents: 95_001, deductions_cents: 25_000, net_cents: 70_001,
        components: [{ id: 'applied', name: 'Cash advance', amount_cents: 15_000, scheduled_debt: true, cutoff_deduction_id: 'advance' }],
      }],
    }] : [],
  }));
  const periods = vi.fn((month = '') => of({
    data: month === '2026-08' ? [
      { start: '2026-08-01', end: '2026-08-15', label: 'Aug 1–15', suggested: true },
      { start: '2026-08-16', end: '2026-08-31', label: 'Aug 16–31' },
    ] : [
      { start: '2026-09-01', end: '2026-09-15', label: 'Sep 1–15', suggested: true },
      { start: '2026-09-16', end: '2026-09-30', release: '2026-10-03', label: 'Sep 16–30' },
    ],
    meta: { month: month || '2026-09' },
  }));
  TestBed.configureTestingModule({
    providers: [
      provideRouter([{ path: 'payroll/crew', component: CrewTripsPage }]),
      {
        provide: PayrollService,
        useValue: { periods, list, create, pdf },
      },
      { provide: CrewPayReportService, useValue: { trips, salaries, deductions, addDeduction } },
      { provide: IdentityService, useValue: { has: () => true } },
    ],
  });

  const harness = await RouterTestingHarness.create('/payroll/crew');
  await harness.fixture.whenStable();
  const page = harness.routeNativeElement!;
  const crewNames = () => [...page.querySelectorAll('tbody th button')].map(button => button.textContent?.trim());
  expect(crewNames()).toEqual(['Sam Cruz', 'Rosa Driver']);
  const action = (label: string) => [...page.querySelectorAll('button')].find(button => button.textContent?.trim() === label)!;
  const includeZero = page.querySelector<HTMLInputElement>('input[type="checkbox"]')!;
  includeZero.click();
  await harness.fixture.whenStable();
  expect(crewNames()).toContain('No Salary');
  action('Print payroll').click();
  expect(pdf).toHaveBeenLastCalledWith('crew-run', undefined, 'driver');
  await harness.fixture.whenStable();
  expect(page.textContent).toContain('No employees with positive basic pay in this group.');
  const group = page.querySelector<HTMLSelectElement>('[aria-label="Payroll PDF group"]')!;
  group.value = 'all';
  group.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  action('Print payroll').click();
  expect(pdf).toHaveBeenLastCalledWith('crew-run', undefined, 'all');
  includeZero.click();
  await harness.fixture.whenStable();
  expect(page.querySelector('.crew-register')).toBeNull();
  expect(page.querySelector('table')?.textContent).not.toContain('Paolo Helper');
  expect(page.textContent).not.toContain('Inactive Driver');
  const samRow = () => [...page.querySelectorAll('tbody tr')].find(row => row.textContent?.includes('Sam Cruz'))!;
  expect(samRow().querySelectorAll('td')[1].textContent?.trim()).toBe('₱1,200.00');
  expect(page.querySelector('table')?.textContent).toContain('₱3,000.00');
  expect(page.querySelector('table')?.textContent).toContain('Rosa Driver');
  page.querySelectorAll<HTMLButtonElement>('[aria-label="Crew role"] button')[1].click();
  await harness.fixture.whenStable();
  expect(page.querySelector('table')?.textContent).toContain('Paolo Helper');
  expect(crewNames()).toEqual(['Sam Cruz', 'Paolo Helper']);
  action('Print payroll').click();
  expect(pdf).toHaveBeenLastCalledWith('crew-run', undefined, 'helper');
  expect(page.querySelector('table')?.textContent).not.toContain('₱3,000.00');
  expect(samRow().querySelectorAll('td')[1].textContent?.trim()).toBe('₱600.00');
  const checkbox = page.querySelector<HTMLInputElement>('input[type="checkbox"]')!;
  expect(checkbox.checked).toBe(false);
  expect(page.textContent).not.toContain('Rosa Driver');
  expect(samRow().querySelectorAll('td')[0].textContent?.trim()).toBe('1');
  expect(page.textContent).toContain('Paolo Helper');
  checkbox.click();
  await harness.fixture.whenStable();
  expect(crewNames()).toEqual(['Sam Cruz', 'Rosa Driver', 'Paolo Helper']);
  expect(page.querySelector('[aria-label="Crew Payroll views"]')).toBeNull();
  expect(trips).toHaveBeenLastCalledWith('2026-09-01', '2026-09-15');
  expect(list).toHaveBeenLastCalledWith({ scope: 'crew', from: '2026-09-01', to: '2026-09-15' });
  expect([...page.querySelectorAll('a')].find((link) => link.textContent?.includes('Open payroll run'))?.href)
    .toContain('run=crew-run');
  const helper = [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Paolo Helper')!;
  expect([...helper.closest('tr')!.querySelectorAll('td')].slice(0, 5).map((cell) => cell.textContent?.trim()))
    .toEqual(['2', '₱450.01', '₱950.01', expect.stringMatching(/₱250.00\s*Draft payroll\s*₱50.00 carried forward/), '₱700.01']);
  helper.click();
  await harness.fixture.whenStable();
  expect(page.querySelector('[aria-label="Covered trips for Paolo Helper"]')?.textContent).toContain('TRIP-02');
  expect(page.textContent).toContain('Fuel stop');

  page.querySelector<HTMLButtonElement>('[aria-label="View summary for Paolo Helper"]')!.click();
  await harness.fixture.whenStable();
  const payslip = page.querySelector('article')!;
  expect(payslip.querySelector('img[alt="CargoRush"]')?.getAttribute('src')).toBe('brand/logo-full.png');
  expect(payslip.textContent).toContain('₱700.01');
  expect(payslip.querySelector('[aria-label="Payslip trip income"]')?.textContent).toContain('TRIP-02');
  expect(payslip.querySelector('[aria-label="Payslip deductions"]')?.textContent).toContain('Fuel stop');
  expect(payslip.querySelector('[aria-label="Payslip deductions"]')?.textContent).toContain('Mart Utang');
  expect(page.querySelector('[aria-label="Crew totals by payroll cutoff"]')?.closest('[hidden]')).not.toBeNull();
  const print = vi.spyOn(window, 'print').mockImplementation(() => undefined);
  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Print payslip')!.click();
  await harness.fixture.whenStable();
  expect(print).toHaveBeenCalledOnce();
  print.mockRestore();
  [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Back to crew totals'))!.click();
  await harness.fixture.whenStable();

  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add deduction')!.click();
  await harness.fixture.whenStable();
  const amount = page.querySelector<HTMLInputElement>('input[name="amount"]')!;
  amount.value = '50.25';
  amount.dispatchEvent(new Event('input'));
  page.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(addDeduction).toHaveBeenCalledWith('employee', {
    from: '2026-09-01', to: '2026-09-15', kind: 'loan', amount_cents: 5_025, note: null,
  });

  const cutoff = page.querySelector('select')!;
  expect(cutoff.value).toBe('2026-09-01');
  cutoff.value = '2026-09-16';
  cutoff.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  expect(trips).toHaveBeenLastCalledWith('2026-09-16', '2026-09-30');
  expect(salaries).toHaveBeenLastCalledWith('2026-09-16', '2026-09-30');
  const laterBalanceRow = [...page.querySelectorAll('tbody tr')].find((row) => row.textContent?.includes('Paolo Helper'))!;
  expect(laterBalanceRow.textContent).toContain('₱323.00 Mart Utang outside this payroll');
  const laterCells = laterBalanceRow.querySelectorAll('td');
  expect(laterCells[3].firstChild?.textContent?.trim()).toBe('—');
  expect([...laterCells[3].querySelectorAll('span')].map((note) => note.textContent?.trim()))
    .toEqual(['₱500.00 due · awaiting payroll', '₱323.00 Mart Utang outside this payroll']);
  expect(laterCells[4].textContent?.trim()).toBe('—');
  expect(page.querySelector('[aria-label="Covered trips for Paolo Helper"]')).toBeNull();
  expect(cutoff.value).toBe('2026-09-16');
  const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  action('Payroll run').click();
  await harness.fixture.whenStable();
  expect(create).not.toHaveBeenCalled();
  expect(page.querySelector<HTMLInputElement>('input[name="payDate"]')?.value).toBe('2026-10-03');
  action('Create draft').click();
  await harness.fixture.whenStable();
  expect(create).toHaveBeenCalledExactlyOnceWith({
    scope: 'crew', period_start: '2026-09-16', period_end: '2026-09-30', pay_date: '2026-10-03',
  });
  expect(navigate).toHaveBeenCalledWith(['/payroll/crew/history'], {
    queryParams: { view: 'runs', cutoff: '2026-09-16', month: '2026-09', run: 'new-draft' },
  });
  navigate.mockRestore();
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await harness.fixture.whenStable();
  expect(trips).toHaveBeenLastCalledWith('2026-09-01', '2026-09-15');
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await harness.fixture.whenStable();
  expect(periods).toHaveBeenLastCalledWith('2026-08');
  expect(trips).toHaveBeenLastCalledWith('2026-08-16', '2026-08-31');
});
