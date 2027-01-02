import { TestBed } from '@angular/core/testing';
import { ActivatedRoute } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { BudgetRequisitionsPage } from './budget-requisitions.page';

it('opens the loan details before an OIC decision', async () => {
  const row = { id: 'loan-1', kind: 'loan', amount_cents: 50000, requester: { name: 'Ana Cruz' },
    note: 'School supplies', loan_term: 3, rate_bp: 300 };
  const decidePayrollRequest = vi.fn(() => of(undefined));
  TestBed.configureTestingModule({ providers: [
    { provide: ActivatedRoute, useValue: { snapshot: { data: { view: 'approvals' } } } },
    { provide: IdentityService, useValue: { me: () => ({ permissions: ['finance.budget.approve'] }) } },
    { provide: FinanceService, useValue: { decidePayrollRequest,
      budgetRequisitions: () => of({ data: [], meta: { pending_payroll_requests: decidePayrollRequest.mock.calls.length ? [] : [row] } }) } },
  ] });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const button = (label: string) => [...page.querySelectorAll('button')].find(item => item.textContent.trim() === label)!;
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(button('Review')).toBeDefined();
  });
  expect(page.textContent).toContain('1 awaiting OIC approval');
  expect(page.textContent).toContain('No pending budget requests.');
  expect(page.querySelector('app-empty-state')).toBeNull();
  expect(page.textContent).not.toContain('School supplies');
  button('Review').click();
  await fixture.whenStable();
  expect(page.querySelector('[role="dialog"]')?.textContent).toContain('School supplies');
  expect(decidePayrollRequest).not.toHaveBeenCalled();
  button('Approve').click();
  await fixture.whenStable();
  expect(decidePayrollRequest).toHaveBeenCalledExactlyOnceWith('loan-1', 'approved');
  expect(page.querySelector('[role="dialog"]')).toBeNull();
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(page.querySelector('app-empty-state')).not.toBeNull();
    expect(button('Review')).toBeUndefined();
  });
});

it.each([
  { transfer_destination: null, destination: 'Cash on hand', feedback: 'Budget request approved.' },
  { transfer_destination: 'coop', destination: 'COOP', feedback: 'Fund transfer approved and recorded in Cash Flow.' },
  { transfer_destination: 'checking', destination: 'Checking', feedback: 'Fund transfer approved and recorded in Cash Flow.' },
])('approves a request funded from Savings to $destination without requiring a note', async ({ transfer_destination, destination, feedback }) => {
  const request = {
    id: 'budget-1', title: 'Fleet fuel', purpose: 'Dispatch fuel', amount_cents: 1_200_000,
    status: 'pending', can_approve: true, can_decline: false, transfer_destination,
  };
  const decideBudget = vi.fn(() => of({ ...request, status: 'approved' }));
  const budgetRequisitions = vi.fn(() => decideBudget.mock.calls.length
    ? of({ data: [], meta: { total: 0 } })
    : of({ data: [request], meta: { total: 1 } }));
  TestBed.configureTestingModule({
    providers: [
      { provide: ActivatedRoute, useValue: { snapshot: { data: { view: 'approvals' } } } },
      { provide: IdentityService, useValue: { me: () => ({ permissions: ['finance.budget.approve'] }) } },
      { provide: FinanceService, useValue: { budgetRequisitions, decideBudget } },
    ],
  });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();

  const approveButton = await vi.waitFor(() => {
    fixture.detectChanges();
    const button = page.querySelector<HTMLButtonElement>('button[aria-label="Approve Fleet fuel"]');
    expect(button).not.toBeNull();
    return button!;
  });
  approveButton.click();
  fixture.detectChanges();
  expect(decideBudget).not.toHaveBeenCalled();
  expect(page.querySelector('[role="dialog"]')?.textContent).toContain(`Approval moves this amount from Savings to ${destination}.`);
  page.querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')!.click();

  expect(decideBudget).toHaveBeenCalledExactlyOnceWith(request.id, 'approved', null);
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(page.querySelector('[role="dialog"]')).toBeNull();
    expect(page.textContent).toContain(feedback);
    expect(page.querySelector('button[aria-label="Approve Fleet fuel"]')).toBeNull();
  });
});

it('lets the requester receive an approved budget before entering a reference', async () => {
  const request = { id: 'budget', title: 'Office cash', purpose: 'Payroll', amount_cents: 10000,
    status: 'approved', can_receive: true, received_at: '', payment_reference: '', can_add_receipt_reference: false };
  const recordBudgetReceipt = vi.fn((_id: string, reference: string | null) => {
    request.can_receive = false;
    request.received_at = '2026-12-27T08:00:00Z';
    request.can_add_receipt_reference = reference === null;
    request.payment_reference = reference ?? '';
    return of(undefined);
  });
  TestBed.configureTestingModule({ providers: [
    { provide: ActivatedRoute, useValue: { snapshot: { data: {} } } },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: FinanceService, useValue: { budgetRequisitions: () => of({ data: [{ ...request }] }), recordBudgetReceipt } },
  ] });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  const page = fixture.nativeElement as HTMLElement;
  const click = async (label: string) => {
    const button = await vi.waitFor(() => {
      fixture.detectChanges();
      const element = Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label);
      expect(element).toBeDefined();
      return element!;
    });
    button.click();
  };
  await click('Receive money');
  await click('Confirm receipt');
  expect(recordBudgetReceipt).toHaveBeenCalledWith('budget', null);
  await click('Add reference');
  fixture.detectChanges();
  const input = page.querySelector<HTMLInputElement>('input[formControlName="reference"]')!;
  input.value = 'RCPT-27';
  input.dispatchEvent(new Event('input'));
  await click('Save reference');
  expect(recordBudgetReceipt).toHaveBeenCalledWith('budget', 'RCPT-27');
});

it('adds and renames subcategories under the selected account', async () => {
  const post = vi.fn((_path, payload) => of({ checking: ['Operational'], cash_on_hand: [payload.name], savings: [] }));
  TestBed.configureTestingModule({ providers: [
    { provide: ActivatedRoute, useValue: { snapshot: { data: {} } } },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: FinanceService, useValue: { budgetRequisitions: () => of({ data: [] }) } },
    { provide: ApiService, useValue: { get: () => of({ checking: ['Operational'], cash_on_hand: [], savings: [] }), post } },
  ] });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const click = (name: string) => [...page.querySelectorAll('button')].find(b => b.textContent.trim() === name)!.click();
  click('Budget Categories');
  await fixture.whenStable();
  const dialog = page.querySelector('[role="dialog"]')!;
  const cash = dialog.querySelector('section[aria-label="Cash on Hand"]')!;
  cash.querySelector<HTMLButtonElement>('[aria-label="Add subcategory to Cash on Hand"]')!.click();
  await fixture.whenStable();
  expect(cash.textContent).not.toContain('Operational');
  const enter = async (value: string) => {
    const input = cash.querySelector('input')!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await fixture.whenStable();
  };
  await enter('Dispatch');
  click('Add');
  await fixture.whenStable();
  expect(post).toHaveBeenCalledWith('finance/budget-categories', { source: 'cash_on_hand', name: 'Dispatch' });
  cash.querySelector<HTMLButtonElement>('[aria-label="Rename Dispatch in Cash on Hand"]')!.click();
  await fixture.whenStable();
  expect(cash.querySelector('input')!.value).toBe('Dispatch');
  await enter('Travel');
  click('Save');
  await fixture.whenStable();
  expect(post).toHaveBeenLastCalledWith('finance/budget-categories', { source: 'cash_on_hand', name: 'Travel', previous: 'Dispatch' });
  expect(cash.textContent).toContain('Travel');
  expect(dialog.querySelector('section[aria-label="Checking"]')?.textContent).toContain('Operational');
});

it('submits a transfer destination through the Treasury budget request form', () => {
  const requestBudget = vi.fn(() => of({}));
  TestBed.configureTestingModule({
    providers: [
      { provide: ActivatedRoute, useValue: { snapshot: { data: {} } } },
      { provide: IdentityService, useValue: { can: (permission: string) => ['finance.view', 'expenses.manage'].includes(permission) } },
      { provide: ApiService, useValue: { get: () => of({ checking: ['Operational'], cash_on_hand: ['Loans'] }) } },
      { provide: FinanceService, useValue: { budgetRequisitions: () => of({ data: [] }), requestBudget } },
    ],
  });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  Array.from(page.querySelectorAll('button')).find(button => button.textContent.trim() === 'Request fund transfer')!.click();
  fixture.detectChanges();

  const dialog = page.querySelector('[role="dialog"]')!;
  const title = dialog.querySelector<HTMLInputElement>('[formControlName="title"]')!;
  const amount = dialog.querySelector<HTMLInputElement>('[formControlName="amount"]')!;
  const purpose = dialog.querySelector<HTMLTextAreaElement>('[formControlName="purpose"]')!;
  const destination = dialog.querySelector<HTMLSelectElement>('[formControlName="transferDestination"]')!;
  for (const [field, value] of [[title, 'Load checking'], [amount, '100.25'], [purpose, 'Pay suppliers']] as const) {
    field.value = value;
    field.dispatchEvent(new Event('input'));
  }
  fixture.detectChanges();
  const submit = dialog.querySelector<HTMLButtonElement>('button[type="submit"]')!;
  expect(submit.disabled).toBe(true);
  destination.value = 'checking';
  destination.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  expect(submit.disabled).toBe(true);
  const category = dialog.querySelector<HTMLSelectElement>('app-budget-subcategory select')!;
  category.value = 'Operational';
  category.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  submit.click();

  expect(requestBudget).toHaveBeenCalledExactlyOnceWith({
    title: 'Load checking', amount_cents: 10_025, purpose: 'Pay suppliers', needed_on: null, transfer_destination: 'checking',
    budget_subcategory: 'Operational',
  });
});

it('opens a COOP transfer from Treasury and submits the fixed cash advance category', () => {
  const requestBudget = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [
    { provide: ActivatedRoute, useValue: { snapshot: { data: {}, queryParams: { transfer: 'coop' } } } },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: FinanceService, useValue: { budgetRequisitions: () => of({ data: [] }), requestBudget } },
  ] });
  const fixture = TestBed.createComponent(BudgetRequisitionsPage);
  fixture.detectChanges();
  const dialog = fixture.nativeElement.querySelector('[role="dialog"]') as HTMLElement;
  expect(dialog.querySelector<HTMLSelectElement>('[formControlName="transferDestination"]')!.value).toBe('coop');
  expect(dialog.querySelector('app-budget-subcategory')).toBeNull();
  const amount = dialog.querySelector<HTMLInputElement>('[formControlName="amount"]')!;
  amount.value = '1000';
  amount.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  dialog.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  expect(requestBudget).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
    amount_cents: 100000, transfer_destination: 'coop', budget_subcategory: 'Cash Advance',
  }));
});
