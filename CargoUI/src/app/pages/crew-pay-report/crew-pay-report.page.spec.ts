import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewPayCutoff, CrewPayReport } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { IdentityService } from '../../services/identity/identity.service';
import { CrewPayReportPage } from './crew-pay-report.page';

it('opens the employee’s cutoff tables and shows estimated and recorded salary', async () => {
  const employee: CrewPayReport['employee'] = {
    employee_id: 'helper-2', driver_id: 'crew-2', employee_no: 'EMP-002',
    name: 'Pedro Santos', role_label: 'Helper', pay_basis: 'per_trip',
    pay_basis_label: 'Per trip', rate_cents: 100000,
  };
  const selected: CrewPayCutoff = {
    start: '2025-11-16', end: '2025-11-25', label: '16–25 Nov 2025', short: '16–25',
    pay_basis: 'per_trip', pay_basis_label: 'Per trip', rate_cents: 100000,
    trips: [], sheet_days: [], counted_trips: 0, withheld_trips: 0, counted_days: 0,
    expected_cents: 100000, trip_salary_cents: 100000, held_whole_cutoff: false, hired_out: [],
    run: {
      id: 'run-2', reference: 'CP-2025-0002', status: 'paid', on_run: true,
      basic_cents: 100000, gross_cents: 100000, deductions_cents: 5000, net_cents: 95000,
      deductions: [{ label: 'Cash advance', amount_cents: 5000 }],
      trips: 1, days_worked: 1, agrees: true,
    },
  };
  const unpaid: CrewPayCutoff = {
    ...selected, start: '2025-11-06', end: '2025-11-15', label: '6–15 Nov 2025', run: null,
    expected_cents: 72500, trip_salary_cents: 72500, counted_trips: 1,
    trips: [{
      id: 'trip-1', reference: 'CTS-0001', on: '2025-11-12', origin: 'Davao City', destination: 'Tagum City',
      plate: 'NCR 4412', seat: 'helper', salary_cents: 72500, pay_cents: 72500,
      driver_allowance_cents: 0, helper_allowance_cents: 0, counted: true,
      withheld_reason: null, paid_on_run: null, paid_on_run_status: null,
    }],
  };
  const report: CrewPayReport = {
    employee, from: '2025-09-01', to: '2025-12-05',
    cutoffs: [
      { ...selected, start: '2025-11-26', end: '2025-12-05', label: '26 Nov–5 Dec 2025', expected_cents: 0, trip_salary_cents: 0, run: null },
      selected,
      unpaid,
    ],
    historical_runs: [{
      ...selected.run!, id: 'run-old', reference: 'CP-2025-0001',
      start: '2025-10-01', end: '2025-10-15', label: '1–15 Oct 2025',
    }],
    totals: { trips: 1, withheld_trips: 0, days: 1, expected_cents: 100000, trip_salary_cents: 100000 },
  };
  const forEmployee = vi.fn(() => of(report));
  TestBed.configureTestingModule({
    providers: [
      provideRouter([{ path: 'crew-pay-report', component: CrewPayReportPage }]),
      { provide: CrewPayReportService, useValue: { forEmployee, roster: () => of([]) } },
      { provide: IdentityService, useValue: { has: () => true } },
    ],
  });

  const harness = await RouterTestingHarness.create();
  await harness.navigateByUrl('/crew-pay-report?employee=helper-2&cutoff=2025-11-16', CrewPayReportPage);
  const history = harness.routeNativeElement!;

  expect(forEmployee).toHaveBeenCalledOnce();
  expect(forEmployee).toHaveBeenCalledWith('helper-2', '2025-09-01', '2025-11-30');
  expect(history.textContent).toContain('CP-2025-0001');
  expect(history.querySelector('a[href="/payroll/crew?run=run-old"]')?.textContent).toContain('View pay run');
  const opened = [...history.querySelectorAll<HTMLButtonElement>('button[aria-expanded="true"]')];
  expect(opened).toHaveLength(2);
  expect(opened[0].textContent).toContain(selected.label);
  expect(opened[0].parentElement?.textContent).toContain('Cash advance');
  expect(opened[0].parentElement?.querySelector('[aria-label="Cutoff salary"]')?.textContent)
    .toContain('₱950.00');
  expect(opened[0].parentElement?.querySelector('a')?.getAttribute('href'))
    .toBe('/payroll/crew?run=run-2&employee=helper-2');
  expect(opened[0].parentElement?.querySelector('[aria-label^="View pay run"]')?.getAttribute('href'))
    .toBe('/payroll/crew?run=run-2');
  expect(opened[1].parentElement?.querySelector('[aria-label="Cutoff salary"]')?.textContent)
    .toContain('₱725.00');
  expect(opened[1].parentElement?.querySelector('tbody')?.textContent).toContain('CTS-0001');
  expect(opened[1].parentElement?.querySelector('[aria-label^="Prepare pay run"]')?.getAttribute('href'))
    .toBe('/payroll/crew?view=runs&month=2025-11&cutoff=2025-11-06');

  opened[1].click();
  harness.detectChanges();
  expect(opened[1].getAttribute('aria-expanded')).toBe('false');
});
