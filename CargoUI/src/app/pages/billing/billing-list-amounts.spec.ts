import { describe, expect, it } from 'vitest';

import { Invoice } from '../../models/billing/billing.model';
import { billingInvoiceTotals, listedAmount, listedBalance } from './billing-list-amounts';

const tripInvoice = (id: string, overrides: Partial<Invoice> = {}): Invoice => ({
  id,
  trip_id: `trip-${id}`,
  billing_number: '005',
  billing_cutoff: { start: '2026-11-16' } as Invoice['billing_cutoff'],
  customer_id: 'demo',
  customer: 'Demo Trading Co.',
  currency: 'PHP',
  direction: 'receivable',
  status: 'pending',
  net_amount_cents: 4_286_500,
  vat_cents: 514_380,
  amount_cents: 4_800_880,
  balance_cents: 4_800_880,
  ...overrides,
} as Invoice);

describe('amounts in the Billing list', () => {
  it('shows the trip rate on each row and the full balance once for the grouped invoice', () => {
    const trips = [tripInvoice('0040'), tripInvoice('0041')];

    expect(trips.map(listedAmount)).toEqual([4_286_500, 4_286_500]);
    expect(trips.map(listedBalance)).toEqual([4_286_500, 4_286_500]);
    expect(billingInvoiceTotals(trips)).toEqual([expect.objectContaining({
      number: '005', subtotal: 8_573_000, vat: 1_028_760, total: 9_601_760, balance: 9_601_760,
    })]);
  });

  it('keeps the remaining VAT in the invoice balance when the trip rate has been paid', () => {
    const trip = tripInvoice('0040', { status: 'partial', balance_cents: 514_380 });

    expect(listedBalance(trip)).toBe(0);
    expect(billingInvoiceTotals([trip])[0].balance).toBe(514_380);
  });

  it('shows standalone invoice amounts and separates numbered groups', () => {
    const manual = tripInvoice('manual', { trip_id: null, billing_number: null });
    const unnumbered = tripInvoice('paid-at-desk', { billing_number: null });
    const other = tripInvoice('other', { billing_number: '006' });

    expect(listedAmount(manual)).toBe(4_800_880);
    expect(listedBalance(manual)).toBe(4_800_880);
    expect(listedBalance(unnumbered)).toBe(4_800_880);
    expect(billingInvoiceTotals([tripInvoice('0040'), manual, unnumbered, other]).map((item) => item.number))
      .toEqual(['005', '006']);
  });
});
