import { HttpResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';

import { ApiService } from '../shared/api.service';
import {
  Aging,
  AwaitingDeliveryTrip,
  BillingTotals,
  Invoice,
  InvoicePayload,
  Payment,
  PaymentPayload,
} from '../../models/billing/billing.model';
import { InvoiceDocument } from '../../models/billing/invoice-document.model';
import { StatementOfAccount } from '../../models/billing/statement-of-account.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';
import { environment } from '../../../environments/environment';

export interface FuelPriceRow {
  date: string;
  cdo_cents: number;
  butuan_cents: number;
}

export type InvoiceReprintFormat = 'billing-sheet' | 'invoice';

export function invoiceReprintFormat(invoice: Pick<Invoice, 'billing_cutoff' | 'billing_status'> | InvoiceDocument): InvoiceReprintFormat {
  return invoice.billing_cutoff && (invoice.billing_status === 'billed' || invoice.billing_status === 'paid')
    ? 'billing-sheet'
    : 'invoice';
}

@Injectable({ providedIn: 'root' })
export class BillingService {
  private readonly api = inject(ApiService);

  list(query?: ListQuery): Observable<Envelope<Invoice[]>> {
    return this.api.envelope<Invoice[]>('billing', query);
  }

  awaitingDelivery(query: ListQuery): Observable<Envelope<AwaitingDeliveryTrip[]>> {
    return this.api.envelope<AwaitingDeliveryTrip[]>('billing/awaiting-delivery', query);
  }

  find(id: string): Observable<Invoice> {
    return this.api.get<Invoice>(`billing/${id}`);
  }

  create(payload: InvoicePayload): Observable<Invoice> {
    return this.api.post<Invoice>('billing', payload);
  }

  update(id: string, payload: Partial<InvoicePayload>): Observable<Invoice> {
    return this.api.patch<Invoice>(`billing/${id}`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`billing/${id}`);
  }

  settle(id: string, details: Partial<PaymentPayload> = {}): Observable<Invoice> {
    return this.api.post<Invoice>(`billing/${id}/settle`, details);
  }

  updateTripStatus(
    ids: string[],
    action: 'billed' | 'paid',
    payment?: Partial<Pick<PaymentPayload, 'paid_on' | 'method' | 'reference'>>,
  ): Observable<void> {
    return this.api.postVoid('billing/trip-status', { invoice_ids: ids, action, ...payment });
  }

  markBilledAndDownload(ids: string[], billingNumbers: Record<string, string>): Observable<HttpResponse<Blob>> {
    return this.api.postBlobResponse('billing/trip-status', { invoice_ids: ids, billing_numbers: billingNumbers, action: 'billed', download_sheet: true });
  }

  reprint(ids: string[], format: InvoiceReprintFormat): Observable<HttpResponse<Blob>> {
    return this.api.postBlobResponse('billing/reprint.pdf', { invoice_ids: ids, format });
  }

  revertCutoff(cutoff: string, customerId: string, ids: string[]): Observable<void> {
    return this.api.postVoid('billing/revert-cutoff', { cutoff, customer_id: customerId, invoice_ids: ids });
  }

  downloadCutoff(cutoff: string, customerId: string): Observable<HttpResponse<Blob>> {
    return this.api.blobResponse('billing/cutoff.pdf', { cutoff, customer_id: customerId });
  }

  uploadFuelPricing(prices: File | FuelPriceRow[], cutoff: string, customerId: string): Observable<{
    id: string;
    cutoff_start: string;
    status: 'approved' | 'pending';
    changes_count?: number;
  }> {
    if (Array.isArray(prices)) return this.api.post('billing/fuel-reviews', { cutoff, customer_id: customerId, rows: prices });

    const form = new FormData();
    form.append('image', prices);
    form.append('cutoff', cutoff);
    form.append('customer_id', customerId);
    return this.api.postForm('billing/fuel-reviews', form);
  }

  document(id: string): Observable<InvoiceDocument> {
    return this.api.get<InvoiceDocument>(`billing/${id}/document`);
  }

  exportUrl(query: ListQuery & { cutoff?: string } = {}): string {
    const params = new URLSearchParams();

    for (const [key, value] of Object.entries(query)) {
      if (value === null || value === undefined || value === '') continue;

      params.set(key, String(value));
    }

    const search = params.toString();

    return `${environment.apiUrl}/api/v1/billing/export${search === '' ? '' : '?' + search}`;
  }

  totals(): Observable<BillingTotals> {
    return this.api.get<BillingTotals>('billing/totals');
  }

  aging(direction: 'receivable' | 'payable' = 'receivable'): Observable<Aging> {
    return this.api.get<Aging>('billing/aging', { direction });
  }

  statement(
    customerId: string,
    query: { from?: string; to?: string; direction?: 'receivable' | 'payable' } = {},
  ): Observable<StatementOfAccount> {
    return this.api.get<StatementOfAccount>(`billing/statement/${customerId}`, query);
  }

  payments(query?: ListQuery): Observable<Envelope<Payment[]>> {
    return this.api.envelope<Payment[]>('payments', query);
  }

  recordPayment(payload: PaymentPayload): Observable<Payment> {
    return this.api.post<Payment>('payments', payload);
  }

  removePayment(id: string): Observable<void> {
    return this.api.delete(`payments/${id}`);
  }
}
