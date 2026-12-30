import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { NEVER, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { Invoice } from '../../models/billing/billing.model';
import { BillingService } from '../../services/billing/billing.service';
import { CustomerService } from '../../services/customer/customer.service';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { PaymentDialog } from '../../shared/payment-dialog';
import { RecordDialog } from '../../shared/record-dialog';
import { BillingPage } from './billing.page';

function invoice(id: string, customer: string, amount: number): Invoice {
  return {
    id, number: 'INV-' + id, trip_id: 'trip-' + id, customer_id: id, customer, direction: 'receivable',
    issued_at: '2026-12-01', due_at: '2026-12-31', billing_number: '005', billing_status: 'billed',
    status: 'pending', currency: 'PHP', net_amount_cents: amount, amount_cents: amount, paid_cents: 0,
    balance_cents: amount, vat_cents: 0, withholding_cents: 0,
    billing_cutoff: { start: '2026-11-26', end: '2026-12-05', billing_from: '2026-12-06',
      billing_to: '2026-12-10', payment_target: '2026-12-20' },
  } as Invoice;
}

it('keeps customer invoices, payments, selections, downloads and email history separate within the same cutoff', async () => {
  const cdi = invoice('cdi', 'CDI', 150_000);
  const safe = { ...invoice('safe', 'Safeexpress', 390_000), drop_count: 5, drop_fee_cents: 70_000,
    stripping_box_count: 3, stripping_rate_cents: 1255, stripping_fee_cents: 3765 };
  const payable = { ...invoice('supplier', 'Supplier', 80_000), direction: 'payable', customer_id: null,
    trip_id: null, billing_cutoff: null, billing_status: null };
  const downloadCutoff = vi.fn(() => NEVER);
  const revertCutoff = vi.fn(() => of(undefined));
  const history = vi.fn(() => of({ data: [] }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: CustomerService, useValue: { list: ({ page }: { page: number }) => of({
      data: page === 1 ? [{ id: 'cdi', name: 'CDI' }] : [{ id: 'new', name: 'Future customer' }],
      meta: { page, total: 2, per_page: 1 },
    }) } },
    { provide: BillingService, useValue: {
      list: () => of({ data: [cdi, safe, payable] }), awaitingDelivery: () => of({ data: [] }), downloadCutoff, revertCutoff,
    } },
    { provide: ApiService, useValue: { envelope: history } },
  ] });
  vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  const fixture = TestBed.createComponent(BillingPage);
  const page = fixture.componentInstance;
  await fixture.whenStable();
  const selector = fixture.nativeElement.querySelector('select[aria-label="Billing customer"]') as HTMLSelectElement;
  const change = async (id: string) => {
    selector.value = id;
    selector.dispatchEvent(new Event('change'));
    await fixture.whenStable();
  };
  expect(selector.value).toBe('cdi');
  expect(page['rows']()).toEqual([cdi]);
  expect(page['columns']().some(column => column.label === 'Number of drops')).toBe(false);
  expect(page['columns']().some(column => column.label === 'Stripping')).toBe(false);
  page['selectRows']([cdi], true);
  expect(page['billedSelection']()).toEqual([cdi]);
  page['openRevertPrompt']();
  expect(revertCutoff).not.toHaveBeenCalled();
  page['revertCutoff']();
  expect(revertCutoff).toHaveBeenCalledWith('2026-11-26', 'cdi', ['cdi']);
  expect(page['revertPrompt']()).toBeNull();
  await change('safe');
  expect(page['billedSelection']()).toEqual([]);
  expect(page['rows']()).toEqual([safe]);
  const drops = page['columns']().find(column => column.label === 'Number of drops')!;
  expect(drops.value?.(safe)).toBe('5');
  expect(drops.sub?.(safe)).toBe('₱700 extra');
  const stripping = page['columns']().find(column => column.label === 'Stripping')!;
  expect(stripping.value?.(safe)).toBe('₱37.65');
  expect(stripping.sub?.(safe)).toBe('3 boxes × ₱12.55');
  expect(page['receivable']()).toBe(390_000);
  expect(page['payable']()).toBe(0);
  expect(page['groupedInvoices']().map((row) => row.customer)).toEqual(['Safeexpress']);
  expect(page['reprintGroups']()[0].ids).toEqual(['safe']);
  page['recordPayment']();
  expect(TestBed.inject(PaymentDialog).choices()).toEqual([safe]);
  await change('unassigned');
  expect(page['payable']()).toBe(80_000);
  expect(page['rows']()).toEqual([payable]);
  await change('new');
  expect(page['rows']()).toEqual([]);
  page['newInvoice']();
  expect(TestBed.inject(RecordDialog).defaults()).toEqual({ direction: 'receivable', customer_id: 'new' });
  await change('safe');
  page['billingView'].set('email');
  await vi.waitFor(() => {
    fixture.detectChanges();
    expect(history).toHaveBeenCalledWith('billing/email-history', expect.objectContaining({ customer_id: 'safe' }));
  });
  await change('cdi');
  await vi.waitFor(() => expect(history).toHaveBeenLastCalledWith(
    'billing/email-history', expect.objectContaining({ customer_id: 'cdi', page: 1 }),
  ));
  page['downloadCutoff']();
  expect(downloadCutoff).toHaveBeenCalledWith('2026-11-26', 'cdi');
  page['openCutoffFuelHistory']('2026-11-26');
  await vi.waitFor(() => expect(history).toHaveBeenLastCalledWith(
    'billing/fuel-reviews', expect.objectContaining({ customer_id: 'cdi', cutoff: '2026-11-26' }),
  ));
  await change('safe');
  await vi.waitFor(() => expect(history).toHaveBeenLastCalledWith(
    'billing/fuel-reviews', expect.objectContaining({ customer_id: 'safe', cutoff: '2026-11-26' }),
  ));
});

it('waits for an invoice number before billing selected trips', async () => {
  const first: Invoice = { ...invoice('cdi', 'CDI', 100), billing_status: 'pending', billing_number: null };
  const second = { ...first, id: 'second' };
  const markBilledAndDownload = vi.fn(() => NEVER);
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: CustomerService, useValue: { list: () => of({ data: [] }) } },
    { provide: BillingService, useValue: {
      list: () => of({ data: [first, second] }), awaitingDelivery: () => of({ data: [] }), markBilledAndDownload,
    } },
  ] });
  const fixture = TestBed.createComponent(BillingPage);
  await fixture.whenStable();
  const page = fixture.componentInstance;
  page['selectRows']([first, second], true);
  page['openBillingPrompt']();
  page['markBilled']();
  expect(markBilledAndDownload).not.toHaveBeenCalled();
  expect(page['billingSheets']()).toHaveLength(1);
  page['setInvoiceNumber'](page['billingSheets']()[0].key, '00123');
  page['markBilled']();
  expect(markBilledAndDownload).toHaveBeenCalledWith(['cdi', 'second'], { cdi: '00123', second: '00123' });
});

it('keeps the CDI CDO year-end and January cutoffs separate when selecting and billing trips', async () => {
  const common = { customer_id: 'cdi', billing_number: null, billing_status: 'pending' as const };
  const dec = { ...invoice('dec', 'CDI - CDO', 10000), ...common, billing_cutoff: {
    start: '2026-12-26', end: '2026-12-31', billing_from: '2027-01-02', billing_to: '2027-01-03', payment_target: '2027-01-19',
  } };
  const jan = { ...invoice('jan', 'CDI - CDO', 25000), ...common, billing_cutoff: {
    start: '2027-01-01', end: '2027-01-05', billing_from: '2027-01-07', billing_to: '2027-01-08', payment_target: '2027-01-19',
  } };
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: CustomerService, useValue: { list: () => of({ data: [] }) } },
    { provide: BillingService, useValue: {
      list: () => of({ data: [dec, jan] }), awaitingDelivery: () => of({ data: [] }),
    } },
  ] });
  const fixture = TestBed.createComponent(BillingPage);
  await fixture.whenStable();
  const page = fixture.componentInstance;
  expect(page['rows']()).toEqual([jan]);
  expect(page['cutoffNavigation']().hint).toBe('First cutoff of the year');
  page['selectRows']([jan], true);
  page['browseCutoff'](page['cutoffNavigation']().previous);
  expect(page['rows']()).toEqual([dec]);
  expect(page['pendingSelection']()).toEqual([]);
  expect(page['cutoffNavigation']().hint).toBe('Year-end cutoff');
  page['browseCutoff']('all');
  page['selectRows']([dec, jan], true);
  page['openBillingPrompt']();
  expect(page['billingSheets']().map(sheet => sheet.ids)).toEqual([['jan'], ['dec']]);
});

it('keeps customers selectable while hiding scheduled trips until invoiced', async () => {
  const trip = {
    id: 'trip-safe', reference: 'CTS-121926-00281', origin: 'N&G Industrial', destination: 'AURORA',
    customer_id: 'safe', customer: 'Safeexpress', status: 'scheduled', scheduled_at: '2026-12-20T07:03:00Z',
    price_cents: 876354, currency: 'PHP', scheduled_cutoff: { start: '2026-12-16', end: '2026-12-25' },
  };
  const other = { ...trip, id: 'trip-cdi', reference: 'CTS-121926-00282', customer_id: 'cdi', customer: 'CDI' };
  const invoices: Invoice[] = [];
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: CustomerService, useValue: { list: () => of({ data: [] }) } },
    { provide: BillingService, useValue: {
      list: () => of({ data: invoices }), awaitingDelivery: () => of({ data: [trip, other] }),
    } },
  ] });
  vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  const fixture = TestBed.createComponent(BillingPage);
  const page = fixture.componentInstance;
  await fixture.whenStable();
  page['chooseAccount']('safe');
  await fixture.whenStable();
  const view = fixture.nativeElement as HTMLElement;
  expect(page['accountId']()).toBe('safe');
  expect(view.textContent).not.toMatch(/awaiting delivery/i);
  expect(view.textContent).not.toContain(trip.reference);
  expect(view.textContent).not.toContain(other.reference);
  expect(view.textContent).not.toContain('₱8,763.54');
  expect(view.textContent).not.toContain('N&G Industrial → AURORA');
  expect(page['rows']()).toEqual([]);
  expect(page['receivable']()).toBe(0);
  expect(page['openInvoices']()).toEqual([]);
  expect(page['reprintGroups']()).toEqual([]);
  expect(Array.from(view.querySelectorAll('button')).find((button) => button.textContent?.includes('Export CSV'))?.disabled).toBe(true);
  page['chooseAccount']('cdi');
  await fixture.whenStable();
  expect(page['accountId']()).toBe('cdi');
  expect(view.textContent).not.toContain(other.reference);
  expect(view.textContent).not.toContain(trip.reference);
  page['chooseAccount']('safe');
  invoices.push(invoice('safe', 'Safeexpress', 876354));
  page['list'].refresh();
  await fixture.whenStable();
  expect(page['rows']()).toEqual(invoices);
  expect(page['receivable']()).toBe(876354);
});
