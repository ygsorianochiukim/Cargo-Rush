import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { StoreCreditService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { MartUtangPage } from './mart-utang.page';

it('opens the existing store tab from the balance list with read-only payroll access', async () => {
  const forEmployee = vi.fn(() => of({
    balance_cents: 2460,
    rows: [{ id: 'row-1', kind: 'charge', description: 'eMart purchase', amount_cents: 2460 }],
    debt_transactions: [{ id: 'advance-1', kind: 'cash_advance', amount_cents: 20000, payroll_status: 'paid', payroll_reference: 'PAY-01' }],
    mart_loan_transitions: [{ id: 'transition-1', principal_cents: 12500, loan_term: 2, loan_rate_bp: 150,
      source_reference: 'PAY-02', first_cutoff_end: '2026-09-30', total_repayment_cents: 12782 }],
  }));
  const employees = vi.fn(() => of({
    data: [{ id: 'employee-1', employee_no: 'EMP-001', full_name: 'Test Employee', balance_cents: 2460 }],
    meta: { total: 1 },
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { has: () => false } },
    { provide: StoreCreditService, useValue: { employees, forEmployee } },
  ] });
  const fixture = TestBed.createComponent(MartUtangPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(page.querySelector('a[href="/emart"]')).toBeNull();
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(page.textContent).toContain('EMP-001');
  });

  page.querySelector<HTMLButtonElement>('button[aria-label="View tab for Test Employee"]')!.click();
  fixture.detectChanges();
  await fixture.whenStable();
  const ledger = page.querySelector('[role="dialog"]')!;
  expect(forEmployee).toHaveBeenCalledWith('employee-1');
  expect(ledger.textContent).toContain('eMart purchase');
  expect(ledger.textContent).toContain('₱24.60');
  expect(ledger.querySelector('form')).toBeNull();
  expect(ledger.querySelector('[aria-label="Remove line"]')).toBeNull();
  expect(ledger.textContent).not.toContain('Add existing balance');

  const openHistory = (label: string) => {
    [...ledger.querySelectorAll('button')].find((button) => button.textContent?.trim() === label)!.click();
    fixture.detectChanges();
  };
  openHistory('Loans & cash advances');
  expect(ledger.textContent).toContain('PAY-01');
  expect(ledger.textContent).not.toContain('eMart purchase');
  openHistory('Transition history');
  expect(ledger.textContent).toContain('₱125.00 transferred from Mart Utang to loan');
  expect(ledger.textContent).toContain('2 cutoffs at 1.5% per cutoff');
});

it('adds an existing balance using only the amount and refreshes the ledger total', async () => {
  const employee = { id: 'employee-1', employee_no: 'EMP-001', full_name: 'Test Employee' };
  let balance = 2460;
  const add = vi.fn((_employeeId: string, payload: { amount_cents: number }) => {
    balance += payload.amount_cents;
    return of({});
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { has: () => true } },
    { provide: StoreCreditService, useValue: {
      employees: () => of({ data: [{ ...employee, balance_cents: balance }], meta: { total: 1 } }),
      forEmployee: () => of({ rows: [], balance_cents: balance }),
      add,
    } },
  ] });
  const fixture = TestBed.createComponent(MartUtangPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(page.querySelector('a[href="/emart"]')?.textContent?.trim()).toBe('Mart Products');
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(page.textContent).toContain(employee.employee_no);
  });

  page.querySelector<HTMLButtonElement>('button[aria-label="View tab for Test Employee"]')!.click();
  fixture.detectChanges();
  const ledger = page.querySelector('[role="dialog"]')!;
  [...ledger.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add existing balance')!.click();
  fixture.detectChanges();

  const form = ledger.querySelector('form')!;
  const fields = form.querySelectorAll<HTMLInputElement>('input, select, textarea');
  expect(fields).toHaveLength(1);
  expect(fields[0].inputMode).toBe('decimal');
  const save = form.querySelector<HTMLButtonElement>('button[type="submit"]')!;
  expect(save.disabled).toBe(true);
  fields[0].value = '125.45';
  fields[0].dispatchEvent(new Event('input'));
  fixture.detectChanges();
  save.click();
  await fixture.whenStable();
  fixture.detectChanges();

  expect(add).toHaveBeenCalledExactlyOnceWith(employee.id, {
    kind: 'charge', amount_cents: 12545, description: 'Existing balance',
  });
  expect(ledger.textContent).toContain('₱150.05');
});
