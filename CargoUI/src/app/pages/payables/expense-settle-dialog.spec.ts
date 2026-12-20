import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ExpenseService } from '../../services/expense/expense.service';
import { ExpenseSettleDialog } from './expense-settle-dialog';

it('passes the saved rental payment reference to the document download', () => {
  const settle = vi.fn(() => of({ id: 'rent', cash_flow_payment_id: 'payment-1' }));
  TestBed.configureTestingModule({ providers: [{ provide: ExpenseService, useValue: { settle } }] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', {
    id: 'rent', category_key: 'truck-rental', amount_cents: 5000000, cash_flow_payment_source: 'cash_on_hand',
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
  TestBed.configureTestingModule({ providers: [{ provide: ExpenseService, useValue: { settle } }] });
  const fixture = TestBed.createComponent(ExpenseSettleDialog);
  fixture.componentRef.setInput('expense', { id: 'rent', amount_cents: 5000000, cash_flow_payment_source: 'checking' });
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('select')?.value).toBe('checking');
  Array.from(page.querySelectorAll('button')).find(button => button.textContent?.trim() === 'Settle expense')!.click();
  expect(settle).toHaveBeenCalledExactlyOnceWith('rent', 'checking');
});

it('requires a balance before settling an expense and sends the selected source', () => {
  const settle = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [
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
  expect(button.disabled).toBe(false);
  button.click();

  expect(settle).toHaveBeenCalledExactlyOnceWith('expense-1', 'savings');
});
