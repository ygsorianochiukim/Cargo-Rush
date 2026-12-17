import { TestBed } from '@angular/core/testing';
import { ActivatedRoute } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { BudgetRequisitionsPage } from './budget-requisitions.page';

it.each([
  { transfer_destination: null, destination: 'Cash on hand', feedback: 'Budget request approved.' },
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

it('submits a transfer destination through the Treasury budget request form', () => {
  const requestBudget = vi.fn(() => of({}));
  TestBed.configureTestingModule({
    providers: [
      { provide: ActivatedRoute, useValue: { snapshot: { data: {} } } },
      { provide: IdentityService, useValue: { can: (permission: string) => ['finance.view', 'expenses.manage'].includes(permission) } },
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
  submit.click();

  expect(requestBudget).toHaveBeenCalledExactlyOnceWith({
    title: 'Load checking', amount_cents: 10_025, purpose: 'Pay suppliers', needed_on: null, transfer_destination: 'checking',
  });
});
