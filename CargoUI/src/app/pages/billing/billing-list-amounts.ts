import { Invoice } from '../../models/billing/billing.model';

function isTripReceivable(invoice: Invoice): boolean {
  return invoice.direction === 'receivable' && invoice.trip_id !== null;
}

export function listedAmount(invoice: Invoice): number {
  return isTripReceivable(invoice) ? invoice.net_amount_cents : invoice.amount_cents;
}

export function listedBalance(invoice: Invoice): number {
  if (!isTripReceivable(invoice) || invoice.balance_cents === 0) return invoice.balance_cents;

  const groupedVat = invoice.billing_number ? invoice.vat_cents : 0;
  return Math.max(0, invoice.balance_cents + invoice.withholding_cents - groupedVat);
}

interface BillingInvoiceTotals {
  key: string;
  number: string;
  customer: string;
  currency: string;
  subtotal: number;
  vat: number;
  total: number;
  withholding: number;
  balance: number;
}

export function billingInvoiceTotals(invoices: readonly Invoice[]): BillingInvoiceTotals[] {
  const groups = new Map<string, BillingInvoiceTotals>();
  for (const invoice of invoices) {
    if (!isTripReceivable(invoice) || !invoice.billing_number || invoice.status === 'cancelled') continue;

    const key = invoice.customer_id && invoice.billing_cutoff
      ? [invoice.customer_id, invoice.billing_cutoff.start, invoice.currency, invoice.billing_number].join('|')
      : invoice.id;
    const group = groups.get(key) ?? {
      key, number: invoice.billing_number, customer: invoice.customer, currency: invoice.currency,
      subtotal: 0, vat: 0, total: 0, withholding: 0, balance: 0,
    };
    group.subtotal += invoice.net_amount_cents;
    group.vat += invoice.vat_cents;
    group.total += invoice.amount_cents;
    group.withholding += invoice.withholding_cents;
    group.balance += invoice.balance_cents;
    groups.set(key, group);
  }

  return [...groups.values()];
}
