import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it } from 'vitest';

import { Expense } from '../../models/expense/expense.model';
import { RecordDialog } from '../../shared/record-dialog';
import { RecordForm } from '../../shared/record-form';
import { ApiService } from '../shared/api.service';
import { SupplierService } from '../supplier/supplier.service';
import { TripService } from '../trip/trip.service';
import { expenseSpec } from './expense.form';
import { PaymentSourceService } from '../accounting/payment-source.service';
import { ExpenseService } from './expense.service';

it('loads the selected account subcategories on New Expense and clears them on account changes', async () => {
  TestBed.configureTestingModule({ providers: [
    { provide: ExpenseService, useValue: { categories: () => of([{ id: 'rent', name: 'Truck Rental' }]) } },
    { provide: SupplierService, useValue: { options: () => of([]) } },
    { provide: TripService, useValue: { list: () => of({ data: [] }) } },
    { provide: PaymentSourceService, useValue: { list: () => of({ data: [{ id: 'visa', label: 'Fleet Visa 0412' }] }) } },
    { provide: ApiService, useValue: { get: () => of({ savings: ['Reserve'], cash_on_hand: ['Operational'], checking: ['Others'] }) } },
  ] });
  const fixture = TestBed.createComponent(RecordForm);
  const spec = TestBed.runInInjectionContext(expenseSpec);
  const dialog = TestBed.inject(RecordDialog);
  dialog.create(spec);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const select = (field: HTMLSelectElement, value: string) => {
    field.value = value;
    field.dispatchEvent(new Event('change'));
    fixture.detectChanges();
  };
  const source = Array.from(page.querySelectorAll('select')).find(el => el.querySelector('option[value="savings"]'))!;
  const sub = () => page.querySelector<HTMLSelectElement>('app-budget-subcategory select');
  expect(sub()).toBeNull();
  select(source, 'savings');
  expect(page.querySelector('app-budget-subcategory')?.textContent).toContain('Savings Subcategory');
  expect(sub()?.textContent).toContain('Reserve');
  select(sub()!, 'Reserve');
  select(source, 'cash_on_hand');
  expect(sub()?.value).toBe('');
  expect(sub()?.textContent).not.toContain('Reserve');
  expect(sub()?.textContent).toContain('Operational');
  select(source, 'checking');
  expect(sub()?.textContent).toContain('Others');
  select(source, 'credit_card');
  expect(sub()).toBeNull();
  const card = () => page.querySelector<HTMLSelectElement>('app-credit-card-field select');
  expect(card()?.textContent).toContain('Fleet Visa 0412');
  select(card()!, 'visa');
  select(source, 'checking');
  expect(card()).toBeNull();
  select(source, 'credit_card');
  expect(card()?.value).toBe('');
  dialog.edit(spec, { id: 'expense', cash_flow_payment_source: 'savings', amount_cents: 500, budget_subcategory: 'Reserve' } as Expense);
  fixture.detectChanges();
  await fixture.whenStable();
  expect(sub()?.value).toBe('Reserve');
});

it('uses the three Cash Flow balances for Paid with without sending a wallet ID', () => {
  TestBed.configureTestingModule({ providers: [
    { provide: ExpenseService, useValue: { categories: () => of([]) } },
    { provide: SupplierService, useValue: { options: () => of([]) } },
    { provide: TripService, useValue: { list: () => of({ data: [] }) } },
  ] });
  const spec = TestBed.runInInjectionContext(expenseSpec);
  const field = spec.fields.find(f => f.label === 'Paid With')!;
  expect(field.options?.(null)).toEqual([
    { value: 'checking', label: 'Checking' },
    { value: 'cash_on_hand', label: 'Cash on Hand' },
    { value: 'savings', label: 'Savings' },
    { value: 'credit_card', label: 'Charge to credit card' },
  ]);
  const form = spec.toForm!({ status: 'pending', cash_flow_payment_source: 'savings', budget_subcategory: 'Reserve', amount_cents: 5000000 } as Expense);
  expect(form[field.key]).toBe('savings');
  expect(spec.toPayload(form)).toMatchObject({ status: 'pending', cash_flow_payment_source: 'savings', budget_subcategory: 'Reserve' });
  expect(spec.toPayload(form)).not.toHaveProperty('payment_source_id');
  expect(spec.toPayload({ ...form, [field.key]: '' })).toMatchObject({ cash_flow_payment_source: null });

  const card = spec.toForm!({
    status: 'active', is_credit_card_charge: true, payment_source_id: 'visa', cash_flow_payment_source: 'checking', amount_cents: 45_000,
  } as Expense);
  expect(card[field.key]).toBe('credit_card');
  expect(spec.toPayload(card)).toMatchObject({ is_credit_card_charge: true, payment_source_id: 'visa' });
  expect(spec.toPayload(card)).not.toHaveProperty('cash_flow_payment_source');
  expect(spec.toPayload(card)).not.toHaveProperty('status');
});
