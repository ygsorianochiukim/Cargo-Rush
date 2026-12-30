import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { PaymentSourceService } from '../../services/accounting/payment-source.service';
import { ExpenseService } from '../../services/expense/expense.service';
import { ApiService } from '../../services/shared/api.service';
import { ExpenseSettleDialog } from './expense-settle-dialog';

const budgets = { provide: ApiService, useValue: {
  get: () => of({ cash_on_hand: ['Operational'], checking: ['Others'], savings: ['Reserve'] }),
} };

it('passes the saved rental payment reference to the document download', () => {
  const settle = vi.fn(() => of({ id: 'rent', cash_flow_payment_id: 'payment-1' }));
  TestBed.configureTestingModule({ providers: [budgets, { provide: ExpenseService, useValue: { settle } }] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', {
    id: 'rent', category_key: 'truck-rental', amount_cents: 5000000, cash_flow_payment_source: 'cash_on_hand',
    budget_subcategory: 'Operational',
  });
  const saved = vi.fn();
  fixture.componentInstance.settled.subscribe(saved);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.textContent).toContain('Downloads the SOA.');
  expect(page.textContent).not.toContain('receipt');
  expect(saved).not.toHaveBeenCalled();
  Array.from(page.querySelectorAll('button')).find(button => button.textContent?.trim() === 'Settle expense')!.click();
  expect(saved).toHaveBeenCalledExactlyOnceWith('payment-1');
});

it('preselects the balance saved on the pending expense', () => {
  const settle = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [budgets, { provide: ExpenseService, useValue: { settle } }] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', { id: 'rent', amount_cents: 5000000, cash_flow_payment_source: 'checking', budget_subcategory: 'Others' });
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('select')?.value).toBe('checking');
  expect(page.querySelector<HTMLSelectElement>('app-budget-subcategory select')?.value).toBe('Others');
  Array.from(page.querySelectorAll('button')).find(button => button.textContent?.trim() === 'Settle expense')!.click();
  expect(settle).toHaveBeenCalledExactlyOnceWith('rent', 'checking', 'Others', undefined);
});

it('requires a balance before settling an expense and sends the selected source', () => {
  const settle = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [
    budgets,
    { provide: ExpenseService, useValue: { settle } },
  ] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', { id: 'expense-1', payee: 'Truck parts', amount_cents: 25_000 });
  fixture.detectChanges();

  const page = fixture.nativeElement as HTMLElement;
  const button = Array.from(page.querySelectorAll('button')).find((element) => element.textContent?.trim() === 'Settle expense')!;
  expect(button.disabled).toBe(true);
  const balance = page.querySelector('select')!;
  expect(Array.from(balance.options, (option) => option.value)).toEqual(['', 'checking', 'cash_on_hand', 'savings']);
  balance.value = 'savings';
  balance.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  expect(button.disabled).toBe(true);
  const category = page.querySelector<HTMLSelectElement>('app-budget-subcategory select')!;
  category.value = 'Reserve';
  category.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  expect(button.disabled).toBe(false);
  button.click();

  expect(settle).toHaveBeenCalledExactlyOnceWith('expense-1', 'savings', 'Reserve', undefined);
});

it.each([true, false])('confirms the card alongside the paying account (already linked %s)', linked => {
  const settle = vi.fn(() => of({}));
  const list = vi.fn(() => of({ data: [{ id: 'visa', label: 'Fleet Visa 0412' }] }));
  TestBed.configureTestingModule({ providers: [
    budgets, { provide: ExpenseService, useValue: { settle } }, { provide: PaymentSourceService, useValue: { list } },
  ] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', {
    id: 'charge', amount_cents: 35000, is_credit_card_charge: true,
    payment_source_id: linked ? 'visa' : null, credit_card_label: linked ? 'Fleet Visa 0412' : null,
  });
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.textContent).toContain('Fleet Visa 0412');
  const button = Array.from(page.querySelectorAll('button')).find(btn => btn.textContent?.trim() === 'Settle expense')!;
  const select = (selector: string, value: string) => {
    const control = page.querySelector<HTMLSelectElement>(selector + ' select')!;
    control.value = value;
    control.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  };
  select('app-cash-flow-source-field', 'checking');
  select('app-budget-subcategory', 'Others');
  if (linked) {
    expect(list).not.toHaveBeenCalled();
  } else {
    expect(list).toHaveBeenCalledWith(expect.objectContaining({ active: 1, kind: 'credit_card' }));
    expect(button.disabled).toBe(true);
    select('app-credit-card-field', 'visa');
  }
  button.click();
  expect(settle).toHaveBeenCalledExactlyOnceWith('charge', 'checking', 'Others', 'visa');
});
