import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it } from 'vitest';

import { Expense } from '../../models/expense/expense.model';
import { SupplierService } from '../supplier/supplier.service';
import { TripService } from '../trip/trip.service';
import { expenseSpec } from './expense.form';
import { ExpenseService } from './expense.service';

it('uses the three Cash Flow balances for Paid with without sending a wallet ID', () => {
  TestBed.configureTestingModule({ providers: [
    { provide: ExpenseService, useValue: { categories: () => of([]) } },
    { provide: SupplierService, useValue: { options: () => of([]) } },
    { provide: TripService, useValue: { list: () => of({ data: [] }) } },
  ] });
  const spec = TestBed.runInInjectionContext(expenseSpec);
  const field = spec.fields.find(f => f.label === 'Paid with')!;
  expect(field.options?.(null)).toEqual([
    { value: 'cash_on_hand', label: 'Cash on hand' },
    { value: 'savings', label: 'Savings' },
    { value: 'checking', label: 'Checking' },
    { value: 'credit_card', label: 'Charge to credit card' },
  ]);
  const form = spec.toForm!({ status: 'pending', cash_flow_payment_source: 'savings', amount_cents: 5000000 } as Expense);
  expect(form[field.key]).toBe('savings');
  expect(spec.toPayload(form)).toMatchObject({ status: 'pending', cash_flow_payment_source: 'savings' });
  expect(spec.toPayload(form)).not.toHaveProperty('payment_source_id');
  expect(spec.toPayload({ ...form, [field.key]: '' })).toMatchObject({ cash_flow_payment_source: null });

  const card = spec.toForm!({
    status: 'active', is_credit_card_charge: true, cash_flow_payment_source: 'checking', amount_cents: 45_000,
  } as Expense);
  expect(card[field.key]).toBe('credit_card');
  expect(spec.toPayload(card)).toMatchObject({ is_credit_card_charge: true });
  expect(spec.toPayload(card)).not.toHaveProperty('cash_flow_payment_source');
  expect(spec.toPayload(card)).not.toHaveProperty('status');
});
