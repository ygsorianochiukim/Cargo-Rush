import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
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
    driver_id: 'helper', employee_id: 'employee', name: 'Paolo Helper', role_label: 'Helper', trip_pay_cents: 95_001, trips: [
      { id: from, pay_cents: 45_001 }, { id: from + '-second', pay_cents: 50_000 },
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
  const list = vi.fn(({ from }) => of({
    data: from === '2026-09-01' ? [{
      id: 'crew-run', period_start: from, period_end: '2026-09-15',
      lines: [{ employee_id: 'employee', store_deduction_cents: 10_000, debt_carried_forward_cents: 5_000,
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
      { start: '2026-09-16', end: '2026-09-30', label: 'Sep 16–30' },
    ],
    meta: { month: month || '2026-09' },
  }));
  TestBed.configureTestingModule({
    providers: [
      provideRouter([{ path: 'payroll/crew', component: CrewTripsPage }]),
      {
        provide: PayrollService,
        useValue: { periods, list },
      },
      { provide: CrewPayReportService, useValue: { trips, salaries, deductions, addDeduction } },
      { provide: IdentityService, useValue: { has: () => true } },
    ],
  });

  const harness = await RouterTestingHarness.create('/payroll/crew');
  await harness.fixture.whenStable();
  const page = harness.routeNativeElement!;
  expect(page.querySelector('table')?.textContent).toContain('Paolo Helper');
  expect(page.querySelector('table')?.textContent).toContain('Rosa Driver');
  expect(page.querySelector('[aria-label="Crew Payroll views"]')).toBeNull();
  expect(trips).toHaveBeenLastCalledWith('2026-09-01', '2026-09-15');
  expect(list).toHaveBeenLastCalledWith({ scope: 'crew', from: '2026-09-01', to: '2026-09-15' });
  expect([...page.querySelectorAll('a')].find((link) => link.textContent?.includes('Open payroll run'))?.href)
    .toContain('run=crew-run');
  const helper = [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Paolo Helper')!;
  expect([...helper.closest('tr')!.querySelectorAll('td')].slice(0, 5).map((cell) => cell.textContent?.trim()))
    .toEqual(['2', '₱450.01', '₱950.01', '₱250.00 ₱50.00 carried forward', '₱700.01']);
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
  expect(laterBalanceRow.textContent).toContain('₱323.00 Mart Utang after this cutoff');
  const laterCells = laterBalanceRow.querySelectorAll('td');
  expect(laterCells[3].firstChild?.textContent?.trim()).toBe('—');
  expect([...laterCells[3].querySelectorAll('span')].map((note) => note.textContent?.trim()))
    .toEqual(['₱500.00 due · awaiting payroll', '₱323.00 Mart Utang after this cutoff']);
  expect(laterCells[4].textContent?.trim()).toBe('—');
  expect(page.querySelector('[aria-label="Covered trips for Paolo Helper"]')).toBeNull();
  expect(cutoff.value).toBe('2026-09-16');
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await harness.fixture.whenStable();
  expect(trips).toHaveBeenLastCalledWith('2026-09-01', '2026-09-15');
  page.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  await harness.fixture.whenStable();
  expect(periods).toHaveBeenLastCalledWith('2026-08');
  expect(trips).toHaveBeenLastCalledWith('2026-08-16', '2026-08-31');
});
