import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewCutoffSalary, PayPeriodOption, PayRun } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { PayComponentService, PayrollService } from '../../services/hr/payroll.service';
import { CompanyService } from '../../services/identity/company.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Confirm } from '../../shared/confirm';
import { PayrollPage } from './payroll.page';

@Component({ template: '' })
class CrewHistoryRoute {}

it('filters the salary table by crew role and browses across payroll months', async () => {
  const cutoff = (index: number, start: string, end: string): PayPeriodOption => ({
    index, start, end, half: 'first', label: start + ' to ' + end,
    release: end, short: start, cutoff: end, days: 10, suggested: false,
  });
  const periods = vi.fn((month = '2026-12') => of({
    meta: { month },
    data: month === '2026-12'
      ? [cutoff(0, '2026-11-26', '2026-12-05'), cutoff(1, '2026-12-06', '2026-12-15')]
      : [cutoff(0, '2026-10-26', '2026-11-05'), cutoff(1, '2026-11-06', '2026-11-15'), cutoff(2, '2026-11-16', '2026-11-25')],
  }));
  const member = (role_label: string, name: string): CrewCutoffSalary => ({
    employee_id: role_label.toLowerCase(), driver_id: role_label.toLowerCase(), name, role_label, employee_no: null, pay_basis_label: 'Per trip',
    trips: [], recorded_cents: null, trip_pay_cents: null, run: null,
  });
  const salaries = vi.fn(() => of([member('Driver', 'Marco'), member('Helper', 'Pedro')]));
  const runs: PayRun[] = [];
  const find = vi.fn((id: string) => of(runs.find((run) => run.id === id)!));

  TestBed.configureTestingModule({
    providers: [
      provideRouter([
        { path: 'payroll/crew', component: PayrollPage, data: { scope: 'crew' } },
        { path: 'crew-pay-report', component: CrewHistoryRoute },
      ]),
      { provide: PayrollService, useValue: { periods, find, list: () => of({ data: runs }) } },
      { provide: CrewPayReportService, useValue: { salaries } },
      { provide: PayComponentService, useValue: { list: () => of({ data: [] }) } },
      { provide: CompanyService, useValue: {} },
      { provide: IdentityService, useValue: { has: () => false } },
      { provide: Confirm, useValue: {} },
    ],
  });

  const harness = await RouterTestingHarness.create();
  await harness.navigateByUrl('/payroll/crew', PayrollPage);
  const view = harness.routeNativeElement!;
  const historyFor = (name: string) => view.querySelector(`[aria-label="Pay history for ${name}"]`);
  expect(historyFor('Marco')).not.toBeNull();

  const helpers = Array.from(view.querySelectorAll<HTMLButtonElement>('[aria-label="Filter crew by role"] button'))
    .find((button) => button.textContent?.includes('Helpers'))!;
  helpers.click();
  harness.detectChanges();
  expect(historyFor('Marco')).toBeNull();
  expect(historyFor('Pedro')?.getAttribute('href')).toContain('cutoff=2026-11-26');

  view.querySelector<HTMLButtonElement>('[aria-label="Previous cutoff"]')!.click();
  harness.detectChanges();
  expect(periods).toHaveBeenLastCalledWith('2026-11');
  expect(salaries).toHaveBeenLastCalledWith('2026-11-16', '2026-11-25');
  expect(historyFor('Pedro')?.getAttribute('href')).toContain('cutoff=2026-11-16');

  view.querySelector<HTMLButtonElement>('[aria-label="Next cutoff"]')!.click();
  harness.detectChanges();
  expect(periods).toHaveBeenLastCalledWith('2026-12');
  expect(salaries).toHaveBeenLastCalledWith('2026-11-26', '2026-12-05');

  runs.push(...[
    { id: 'nov-run', reference: 'CP-2026-0010', period_start: '2026-11-06', period_end: '2026-11-15' },
    { id: 'dec-run', reference: 'CP-2026-0011', period_start: '2026-11-26', period_end: '2026-12-05' },
  ].map((entry): PayRun => ({
    ...entry, period_label: entry.period_start + ' to ' + entry.period_end, pay_date: entry.period_end,
    staff_count: 2, gross_cents: 200000, deductions_cents: 5000, net_cents: 195000, currency: 'PHP',
    status: 'draft', scope: 'crew', scope_label: 'Crew payroll', lines: [],
    approved_at: null, approved_by_name: null, paid_at: null,
    owed_to_agencies_cents: 0, remittance_due_on: entry.period_end,
    remitted_on: null, remittance_no: null, remittance_reference: null,
    journal_entry_id: null, journal_reference: null,
    is_first_cutoff: true, deduct_on: 'split', deduct_on_label: '', deduct_on_detail: '',
    carries_contributions: true, can_edit: true, can_approve: true, can_pay: false, notes: null,
    statutory: { sss: 0, philhealth: 0, pagibig: 0, withholding_tax: 0, other: 5000 },
    employer_contributions: { sss: 0, ec: 0, philhealth: 0, pagibig: 0, total: 0 },
  })));
  await harness.navigateByUrl('/crew-pay-report', CrewHistoryRoute);
  await harness.navigateByUrl('/payroll/crew?view=runs&month=2026-11&cutoff=2026-11-16', PayrollPage);
  const prepared = harness.routeNativeElement!;
  expect(periods).toHaveBeenLastCalledWith('2026-11');
  const cutoffSelect = () => prepared.querySelector<HTMLSelectElement>('[aria-label="Choose a payroll cutoff"]')!;
  expect(cutoffSelect().selectedOptions.item(0)?.textContent).toContain('2026-11-16');
  expect(prepared.textContent).toContain('Create draft');
  expect(prepared.querySelector('app-data-table')).toBeNull();

  const tab = (name: string) => [...prepared.querySelectorAll<HTMLButtonElement>('[aria-label="Crew Payroll views"] button')]
    .find((button) => button.textContent?.trim() === name)!;
  tab('Run history').click();
  harness.detectChanges();
  expect(tab('Run history').getAttribute('aria-pressed')).toBe('true');
  expect(prepared.textContent).not.toContain('Create draft');
  const selectCutoff = (value: string) => {
    const select = cutoffSelect();
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    harness.detectChanges();
  };
  selectCutoff('1');
  const table = prepared.querySelector('app-data-table')!;
  expect(table.textContent).toContain('CP-2026-0010');
  expect(table.textContent).not.toContain('CP-2026-0011');
  expect(table.querySelector('[aria-label="Filter by Pay date"]')).not.toBeNull();
  selectCutoff('all');
  expect(table.textContent).toContain('CP-2026-0010');
  expect(table.textContent).toContain('CP-2026-0011');
  table.querySelector<HTMLButtonElement>('[aria-label="View pay run"]')!.click();
  harness.detectChanges();
  expect(find).toHaveBeenLastCalledWith('nov-run');
  expect(tab('Pay run').getAttribute('aria-pressed')).toBe('true');
  expect(prepared.querySelector('app-data-table')).toBeNull();
  expect(prepared.textContent).toContain('Crew pay for');
  expect(prepared.querySelectorAll('.cr-remittances')).toHaveLength(0);
});
