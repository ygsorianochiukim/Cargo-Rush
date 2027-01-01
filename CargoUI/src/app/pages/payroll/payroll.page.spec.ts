import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of, throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CrewCutoffSalary, PayPeriodOption, PayRun, PayRunLine } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { PayComponentService, PayrollService } from '../../services/hr/payroll.service';
import { CompanyService } from '../../services/identity/company.service';
import { IdentityService } from '../../services/identity/identity.service';
import { ResponseAlerts } from '../../services/shared/response-alert.service';
import { Confirm } from '../../shared/confirm';
import { PayrollPage } from './payroll.page';

@Component({ template: '' })
class CrewHistoryRoute {}

it('shows every office payroll cutoff in the selected month and opens draft setup for that cutoff', async () => {
  const periods = vi.fn((month = '2026-12') => of({
    meta: { month },
    data: [
      { index: 0, start: `${month}-01`, end: `${month}-05`, release: `${month}-10`, label: 'First cutoff', fixed_pay_date: true },
      { index: 1, start: `${month}-16`, end: `${month}-30`, release: `${month}-30`, label: 'Second cutoff' },
    ],
  }));
  const find = vi.fn();
  const create = vi.fn(() => throwError(() => ({
    error: { errors: { pay_date: ['Check the scheduled pay date.'] } },
  })));
  TestBed.configureTestingModule({
    providers: [
      provideRouter([{ path: 'payroll', component: PayrollPage, data: { scope: 'office' } }]),
      { provide: PayrollService, useValue: { periods, find, create, list: () => of({ data: [] }) } },
      { provide: PayComponentService, useValue: { list: () => of({ data: [] }) } },
      { provide: CompanyService, useValue: {} },
      { provide: IdentityService, useValue: { has: (permission: string) => permission === 'payroll.manage' } },
      { provide: Confirm, useValue: {} },
    ],
  });

  const harness = await RouterTestingHarness.create();
  await harness.navigateByUrl('/payroll', PayrollPage);
  const view = harness.routeNativeElement!;
  const table = () => view.querySelector('[aria-label="Office payroll cutoffs"]');
  expect(table()?.querySelectorAll('tbody tr')).toHaveLength(2);
  expect(table()?.textContent).toContain('No run yet');
  expect(find).not.toHaveBeenCalled();

  view.querySelector<HTMLButtonElement>('[aria-label="Previous payroll month"]')!.click();
  harness.detectChanges();
  expect(periods).toHaveBeenLastCalledWith('2026-11', 'office');

  view.querySelector<HTMLButtonElement>('[aria-label="Set up payroll for First cutoff"]')!.click();
  harness.detectChanges();
  const scheduledDate = view.querySelector<HTMLInputElement>('[role="dialog"] [type="date"]')!;
  expect(scheduledDate.value).toBe('2026-11-10');
  expect(scheduledDate.readOnly).toBe(true);
  view.querySelector<HTMLButtonElement>('[role="dialog"] [aria-label="Close dialog"]')!.click();
  harness.detectChanges();

  view.querySelector<HTMLButtonElement>('[aria-label="Set up payroll for Second cutoff"]')!.click();
  harness.detectChanges();
  expect(table()?.querySelectorAll('tbody tr')).toHaveLength(2);
  const dialog = view.querySelector('[role="dialog"]')!;
  const payDate = dialog.querySelector<HTMLInputElement>('[type="date"]')!;
  expect(payDate.value).toBe('2026-11-30');
  payDate.value = '2026-12-02';
  payDate.dispatchEvent(new Event('input', { bubbles: true }));
  dialog.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  harness.detectChanges();
  expect(create).toHaveBeenCalledWith({
    scope: 'office', period_start: '2026-11-16', period_end: '2026-11-30', pay_date: '2026-12-02',
  });
  expect(dialog.querySelector('[role="alert"]')?.textContent).toContain('Check the scheduled pay date.');

  [...dialog.querySelectorAll('button')].find((button) => button.textContent?.includes('Cancel'))!.click();
  harness.detectChanges();
  expect(view.querySelector('[role="dialog"]')).toBeNull();
  expect(table()?.querySelectorAll('tbody tr')).toHaveLength(2);
  expect(view.querySelector<HTMLInputElement>('[type="month"]')?.value).toBe('2026-11');
});

it('shows and hides employees with zero basic pay in both office payroll views', async () => {
  const officeLine = (name: string, basicCents: number, netCents: number): PayRunLine => ({
    id: name, employee_id: name, employee_no: null, name, position: 'Accountant', crew: false,
    pay_basis: 'monthly', pay_basis_label: 'Monthly salary', days_worked: 0, sheet_days: 0, trips: 0,
    trip_details: [], hired_out: [], basic_cents: basicCents, gross_cents: basicCents, net_cents: netCents,
    allowance_cents: 0, overtime_cents: 0, adjustments_cents: 0, adjustment_note: null,
    component_earnings_cents: 0, component_deductions_cents: 0, components: [],
    sss_cents: 0, philhealth_cents: 0, pagibig_cents: 0, withholding_tax_cents: 0,
    sss_enrolled: true, philhealth_enrolled: true, pagibig_enrolled: true,
    employer_sss_cents: 0, employer_ec_cents: 0, employer_philhealth_cents: 0, employer_pagibig_cents: 0,
    employer_contributions_cents: 0, other_deductions_cents: basicCents - netCents, store_deduction_cents: 0,
    deductions_cents: basicCents - netCents, deduction_note: null, zero_explanation: null,
  });
  const run: PayRun = {
    id: 'office-run', reference: 'PR-2026-0012', scope: 'office', scope_label: 'Office payroll',
    period_start: '2026-12-06', period_end: '2026-12-15', period_label: 'Dec 6–15', pay_date: '2026-12-20',
    status: 'draft', approved_at: null, approved_by_name: null, paid_at: null,
    owed_to_agencies_cents: 0, remittance_due_on: '2026-12-31', remitted_on: null, remittance_no: null,
    remittance_reference: null, journal_entry_id: null, journal_reference: null,
    is_first_cutoff: false, deduct_on: 'split', deduct_on_label: '', deduct_on_detail: '', carries_contributions: true,
    staff_count: 2, gross_cents: 105_000, deductions_cents: 100_000, net_cents: 5000, currency: 'PHP',
    statutory: { sss: 0, philhealth: 0, pagibig: 0, withholding_tax: 0, other: 100_000 },
    employer_contributions: { sss: 0, ec: 0, philhealth: 0, pagibig: 0, total: 0 },
    can_edit: true, can_approve: true, can_pay: false, notes: null,
    lines: [
      { ...officeLine('Ana Santos', 0, 0), allowance_cents: 5000, gross_cents: 5000, net_cents: 5000 },
      officeLine('Elena Bautista', 100_000, 0),
    ],
  };
  TestBed.configureTestingModule({
    providers: [
      provideRouter([{ path: 'payroll', component: PayrollPage, data: { scope: 'office' } }]),
      { provide: PayrollService, useValue: {
        periods: () => of({ meta: { month: '2026-12' }, data: [] }),
        list: () => of({ data: [run] }), find: () => of(run),
      } },
      { provide: PayComponentService, useValue: { list: () => of({ data: [] }) } },
      { provide: CompanyService, useValue: {} },
      { provide: IdentityService, useValue: { has: () => false } },
      { provide: Confirm, useValue: {} },
    ],
  });

  const harness = await RouterTestingHarness.create('/payroll?run=office-run');
  const page = harness.routeNativeElement!;
  const toggle = page.querySelector<HTMLInputElement>('label:has(input[type="checkbox"]) input')!;
  const names = () => [...page.querySelectorAll('.cr-person > div > div:first-child > p:first-child, tbody tr td:first-child > span.font-semibold')]
    .map((item) => item.textContent?.trim());
  expect(toggle.closest('label')?.textContent).toContain('Show ₱0 basic pay');
  expect(toggle.checked).toBe(true);
  expect(names()).toEqual(['Ana Santos', 'Elena Bautista']);

  toggle.click();
  harness.detectChanges();
  expect(names()).toEqual(['Elena Bautista']);

  [...page.querySelectorAll<HTMLButtonElement>('[role="tab"]')]
    .find((tab) => tab.textContent?.trim() === 'Full register')!.click();
  harness.detectChanges();
  expect(names()).toEqual(['Elena Bautista']);
  expect(page.querySelector('tfoot')?.textContent).toContain('₱1,050.00');

  toggle.click();
  harness.detectChanges();
  expect(names()).toEqual(['Ana Santos', 'Elena Bautista']);
});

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
    trips: [], recorded_cents: null, trip_pay_cents: role_label === 'Driver' ? 0 : 50_000, run: null,
  });
  const salaries = vi.fn(() => of([member('Driver', 'Marco'), member('Helper', 'Pedro')]));
  const runs: PayRun[] = [];
  const list = vi.fn(() => of({ data: runs }));
  const find = vi.fn((id: string) => of(runs.find((run) => run.id === id)!));
  const trip = { id: 'trip1', reference: 'CTS-101', on: '2026-11-10', seat: 'helper' as const,
    plate: 'ABC 123', origin: 'Depot', destination: 'Port', salary_cents: 50_000 };
  const crewTripHistory = vi.fn(() => of([
    { id: 'older', reference: 'CP-9', period: 'October', status: 'paid', basic_cents: 90_000,
      pay_basis_label: 'Monthly salary', recorded_cents: 80_000,
      trips: [{ ...trip, id: 'trip2', reference: 'CTS-102', seat: 'driver', salary_cents: 80_000 }] },
    { id: 'with-pay', reference: 'CP-10', period: 'November', status: 'draft', basic_cents: 50_000, trips: [trip] },
  ]));
  const pdf = vi.fn(() => throwError(() => ({ status: 503 })));

  TestBed.configureTestingModule({
    providers: [
      provideRouter([
        { path: 'payroll/crew', component: PayrollPage, data: { scope: 'crew' } },
        { path: 'crew-pay-report', component: CrewHistoryRoute },
      ]),
      { provide: PayrollService, useValue: { periods, find, list, pdf, crewTripHistory } },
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
  expect(historyFor('Marco')).toBeNull();
  const zeroCheckbox = (element: HTMLElement) => [...element.querySelectorAll('label')]
    .find((label) => label.textContent?.trim() === 'Show ₱0 basic pay')!.querySelector('input')!;
  expect(zeroCheckbox(view).checked).toBe(false);
  expect(historyFor('Pedro')).not.toBeNull();
  zeroCheckbox(view).click();
  harness.detectChanges();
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
    { id: 'overlap', reference: 'CP-2026-0012', period_start: '2026-11-05', period_end: '2026-11-06' },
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
  runs[0].lines = [{
    id: 'no-pay', employee_id: 'driver', employee_no: 'EMP-0007', name: 'Crew Driver', position: 'Driver',
    crew: true, crew_role: 'driver', pay_basis: 'per_trip', pay_basis_label: 'Per trip', days_worked: 0, sheet_days: 0,
    trips: 0, trip_details: [], hired_out: [], basic_cents: 0, allowance_cents: 0, overtime_cents: 0,
    adjustments_cents: 0, adjustment_note: null, component_earnings_cents: 0, component_deductions_cents: 0,
    gross_cents: 0, deductions_cents: 0, net_cents: 0, store_deduction_cents: 0,
    store_outstanding_cents: 322_200, store_carry_forward_cents: 300_000, components: [],
    sss_cents: 0, philhealth_cents: 0, pagibig_cents: 0, withholding_tax_cents: 0, other_deductions_cents: 0,
    sss_enrolled: false, philhealth_enrolled: false, pagibig_enrolled: false, employer_sss_cents: 0,
    employer_ec_cents: 0, employer_philhealth_cents: 0, employer_pagibig_cents: 0, employer_contributions_cents: 0,
    deduction_note: null, zero_explanation: null,
  }];
  runs[0].lines.push({
    ...runs[0].lines[0], id: 'with-pay', employee_id: 'helper', employee_no: 'EMP-0008',
    name: 'Crew Helper', position: 'Delivery Assistant', crew_role: 'helper',
    store_outstanding_cents: 45_000, store_available_cents: 45_000, store_carry_forward_cents: 20_000,
    store_deduction_cents: 25_000, deductions_cents: 25_000,
    trip_details: [trip], trips: 1,
    crew_loan: {
      principal_cents: 700_000, mart_cents: 600_000, interest_cents: 63_000, total_cents: 763_000, rate_bp: 300, term: 3,
      payments: [254_333, 254_333, 254_334].map(amount_cents => ({ amount_cents, interest_cents: 21_000 })),
    },
    basic_cents: 50_000, gross_cents: 50_000, net_cents: 25_000,
  });
  await harness.navigateByUrl('/crew-pay-report', CrewHistoryRoute);
  await harness.navigateByUrl('/payroll/crew?view=runs&month=2026-11&cutoff=2026-11-16', PayrollPage);
  const prepared = harness.routeNativeElement!;
  expect(periods).toHaveBeenLastCalledWith('2026-11');
  const cutoffSelect = () => prepared.querySelector<HTMLSelectElement>('[aria-label="Choose a payroll cutoff"]')!;
  expect(cutoffSelect().selectedOptions.item(0)?.textContent).toContain('2026-11-16');
  expect(prepared.textContent).toContain('Create draft');
  expect(prepared.querySelector('app-data-table')).toBeNull();
  const selectCutoff = (value: string) => {
    const select = cutoffSelect();
    select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    harness.detectChanges();
  };
  selectCutoff('1');
  expect(find).toHaveBeenLastCalledWith('nov-run');
  const alerts = TestBed.inject(ResponseAlerts);
  expect(alerts.warningTitle()).toContain('Crew Helper');
  expect(alerts.message()).toContain('₱200.00 remains');
  expect(alerts.message()).toContain('50% limit');
  alerts.dismiss();
  const explain = () => prepared.querySelector<HTMLButtonElement>('[aria-label="Mart deduction details for Crew Helper"]')!;
  explain().click();
  expect(alerts.warningTitle()).toContain('₱250.00 Mart deduction');
  const schedule = prepared.querySelector('[aria-label="Crew loan schedule"]')!;
  expect(schedule.textContent).toContain('₱7,630.00');
  expect(schedule.textContent).toContain('₱2,543.34');
  const count = prepared.querySelector<HTMLButtonElement>('[aria-label="Trip records for Crew Helper"]')!;
  expect(count.textContent).toContain('1 trip');
  count.click();
  harness.detectChanges();
  await harness.fixture.whenStable();
  expect(crewTripHistory).toHaveBeenCalledWith('with-pay');
  const dialog = prepared.querySelector('[role="dialog"]')!;
  expect(dialog.textContent).toContain('CTS-101');
  expect(dialog.textContent).not.toContain('CTS-102');
  const tripCutoff = dialog.querySelector<HTMLSelectElement>('[aria-label="Trip record cutoff"]')!;
  tripCutoff.value = 'older';
  tripCutoff.dispatchEvent(new Event('change'));
  harness.detectChanges();
  expect(dialog.textContent).toContain('CTS-102');
  expect(dialog.textContent).toContain('₱800.00');
  expect(dialog.textContent).toContain('Monthly salary');
  expect(dialog.textContent).toContain('₱900.00');
  expect(dialog.textContent).not.toContain('CTS-101');
  dialog.querySelector<HTMLButtonElement>('[aria-label="Close dialog"]')!.click();
  harness.detectChanges();
  expect(prepared.textContent).toContain('Crew Helper');
  expect(prepared.textContent).not.toContain('Crew Driver');
  selectCutoff('2');
  expect(prepared.textContent).not.toContain('Crew Helper');
  expect(prepared.textContent).toContain('Create draft');

  const tab = (name: string) => [...prepared.querySelectorAll<HTMLButtonElement>('[aria-label="Crew Payroll views"] button')]
    .find((button) => button.textContent?.trim() === name)!;
  tab('Run history').click();
  harness.detectChanges();
  expect(tab('Run history').getAttribute('aria-pressed')).toBe('true');
  expect(prepared.textContent).not.toContain('Create draft');
  selectCutoff('1');
  const table = prepared.querySelector('app-data-table')!;
  expect(table.textContent).toContain('CP-2026-0010');
  expect(table.textContent).not.toContain('CP-2026-0011');
  expect(table.textContent).not.toContain('CP-2026-0012');
  expect(table.querySelector('[aria-label="Filter by Pay date"]')).not.toBeNull();
  selectCutoff('all');
  expect(table.textContent).toContain('CP-2026-0010');
  expect(table.textContent).toContain('CP-2026-0011');
  expect(table.textContent).toContain('CP-2026-0012');
  table.querySelector<HTMLButtonElement>('[aria-label="View pay run"]')!.click();
  harness.detectChanges();
  expect(find).toHaveBeenLastCalledWith('nov-run');
  expect(tab('Pay run').getAttribute('aria-pressed')).toBe('true');
  expect(prepared.querySelector('app-data-table')).toBeNull();
  expect(prepared.textContent).toContain('Crew pay for');
  expect(prepared.querySelectorAll('.cr-remittances')).toHaveLength(0);
  const selectRole = (label: string) => {
    [...prepared.querySelectorAll<HTMLButtonElement>('[aria-label="Filter crew pay run by role"] button')]
      .find((button) => button.textContent?.trim().startsWith(label))!.click();
    harness.detectChanges();
  };
  const tabView = (label: string) => {
    [...prepared.querySelectorAll<HTMLButtonElement>('[role="tab"]')]
      .find((button) => button.textContent?.trim() === label)!.click();
    harness.detectChanges();
  };
  expect(zeroCheckbox(prepared).checked).toBe(false);
  expect(prepared.textContent).not.toContain('Crew Driver');
  expect(prepared.textContent).toContain('Crew Helper');
  selectRole('Drivers');
  expect(prepared.textContent).toContain('No crew members match these filters.');
  zeroCheckbox(prepared).click();
  harness.detectChanges();
  expect(prepared.textContent).toContain('Crew Driver');
  expect(prepared.querySelector('app-table-view')?.textContent).not.toContain('Crew Helper');
  expect(prepared.querySelector('[aria-label="Crew loan schedule"]')?.textContent).toContain('Crew Helper');
  selectRole('Helpers');
  const exportButton = (name: string) => [...prepared.querySelectorAll('button')].find(button => button.textContent?.trim() === name)!;
  exportButton('Save as PDF').click();
  expect(pdf).toHaveBeenLastCalledWith('nov-run', undefined, 'helper');
  tabView('Full register');
  alerts.dismiss();
  explain().click();
  expect(alerts.message()).toContain('₱200.00 remains');
  expect(prepared.querySelector('app-table-view tbody')?.textContent).toContain('Crew Helper');
  expect(prepared.querySelector('app-table-view tbody')?.textContent).not.toContain('Crew Driver');
  tabView('By crew member');
  selectRole('All crew');
  exportButton('Print').click();
  expect(pdf).toHaveBeenLastCalledWith('nov-run', undefined, 'all');

  const person = prepared.querySelector('.cr-person')!;
  expect(person.textContent).toContain('Mart Utang outstanding ₱3,222.00');
  expect(person.textContent).toContain('No pay available for deduction');
  expect(person.textContent).toMatch(/Held back\s*₱0\.00/);
  const breakdown = person.querySelector<HTMLButtonElement>('button[aria-expanded]')!;
  expect(breakdown.textContent?.trim()).toBe('View breakdown');
  breakdown.click();
  harness.detectChanges();
  expect(breakdown.textContent?.trim()).toBe('Hide breakdown');
  expect(breakdown.getAttribute('aria-expanded')).toBe('true');

  tab('Run history').click();
  harness.detectChanges();
  expect(alerts.message()).toBeNull();
  find.mockReturnValueOnce(throwError(() => ({ status: 503 })));
  prepared.querySelector<HTMLButtonElement>('[aria-label="View pay run"]')!.click();
  harness.detectChanges();
  expect(prepared.querySelector('[role="alert"]')?.textContent).toContain('Could not load this payroll run.');
  expect(prepared.textContent).not.toContain('Save as PDF');
  const listRequests = list.mock.calls.length;
  prepared.querySelector<HTMLButtonElement>('app-error-state button')!.click();
  harness.detectChanges();
  expect(find).toHaveBeenLastCalledWith('nov-run');
  expect(list).toHaveBeenCalledTimes(listRequests);
  expect(prepared.querySelector('.cr-person')).not.toBeNull();

  await harness.navigateByUrl('/crew-pay-report', CrewHistoryRoute);
  find.mockReturnValueOnce(throwError(() => ({ status: 404 })));
  await harness.navigateByUrl('/payroll/crew?run=missing-run&cutoff=2026-11-16&month=2026-11', PayrollPage);
  const history = harness.routeNativeElement!;
  expect(find).toHaveBeenLastCalledWith('missing-run');
  expect(history.textContent).toContain('This payroll run is no longer available. Choose another run.');
  expect(history.querySelector('app-data-table')?.textContent).toContain('CP-2026-0010');
  expect(history.querySelector('app-error-state')).toBeNull();
});
