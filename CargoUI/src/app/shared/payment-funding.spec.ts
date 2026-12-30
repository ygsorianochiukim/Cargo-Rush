import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { Invoice } from '../models/billing/billing.model';
import { PayrollSettleDialog } from '../pages/payables/payroll-settle-dialog';
import { BillingService } from '../services/billing/billing.service';
import { PayrollService } from '../services/hr/payroll.service';
import { ApiService } from '../services/shared/api.service';
import { PaymentDialog, PaymentForm } from './payment-dialog';

const categories = { provide: ApiService, useValue: {
  get: () => of({ checking: ['Payroll'], savings: ['Reserve'], cash_on_hand: ['Operational'] }),
} };

function fundingFields(page: HTMLElement, detect: () => void) {
  const select = (field: string, value: string) => {
    const input = page.querySelector<HTMLSelectElement>(field + ' select')!;
    input.value = value;
    input.dispatchEvent(new Event('change'));
    detect();
  };
  return {
    account: (value: string) => select('app-cash-flow-source-field', value),
    subcategory: (value: string) => select('app-budget-subcategory', value),
  };
}

it('requires both fields for supplier bills and clears the old subcategory when changing accounts', async () => {
  const recordPayment = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [categories, { provide: BillingService, useValue: { recordPayment } }] });
  const fixture = TestBed.createComponent(PaymentForm);
  const dialog = TestBed.inject(PaymentDialog);
  const invoice = { id: 'bill', direction: 'payable', currency: 'PHP', balance_cents: 12000 } as Invoice;
  dialog.forInvoice(invoice);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const submit = Array.from(page.querySelectorAll('button')).find(btn => btn.textContent?.trim() === 'Record payment')!;
  const fields = fundingFields(page, () => fixture.detectChanges());
  expect(submit.disabled).toBe(true);
  fields.account('checking');
  fields.subcategory('Payroll');
  expect(submit.disabled).toBe(false);
  fields.account('savings');
  expect(submit.disabled).toBe(true);
  expect(page.querySelector('app-budget-subcategory')?.textContent).not.toContain('Payroll');
  fields.subcategory('Reserve');
  submit.click();
  expect(recordPayment).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
    funding_source: 'savings', budget_subcategory: 'Reserve', amount_cents: 12000,
  }));
  fixture.detectChanges();
  dialog.forInvoice({ ...invoice, direction: 'receivable' });
  fixture.detectChanges();
  expect(page.querySelector('app-cash-flow-source-field')).toBeNull();
});

it.each([false, true])('uses the chosen payroll funding and never defaults to cash (remittance %s)', remittance => {
  const payroll = { pay: vi.fn(() => of({})), remit: vi.fn(() => of({})), nextRemittanceNo: () => of('R-1') };
  TestBed.configureTestingModule({ providers: [categories, { provide: PayrollService, useValue: payroll }] });
  const fixture = TestBed.createComponent(PayrollSettleDialog);
  fixture.componentRef.setInput('line', {
    id: remittance ? 'run:statutory' : 'run', name: 'Test Run', detail: 'December', amount_cents: 45000,
  });
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const submit = Array.from(page.querySelectorAll('button')).find(btn => btn.textContent?.trim().startsWith('Mark as'))!;
  expect(page.querySelector('select')?.value).toBe('');
  const fields = fundingFields(page, () => fixture.detectChanges());
  fields.account('checking');
  expect(submit.disabled).toBe(true);
  fields.subcategory('Payroll');
  submit.click();
  expect(remittance ? payroll.remit : payroll.pay).toHaveBeenCalledExactlyOnceWith('run', expect.objectContaining({
    funding_source: 'checking', budget_subcategory: 'Payroll',
  }));
});
