import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, input, linkedSignal, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable } from '@angular/core/rxjs-interop';
import { catchError, of, switchMap, timer } from 'rxjs';

import { Envelope } from '../../models/shared/envelope.model';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { ErrorState } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';
import { TableSearch } from '../../shared/table-search';

const statusLabels = {
  queued: 'Queued', sending: 'Sending', sent: 'Sent', forwarded: 'Webhook accepted',
  skipped: 'Skipped', failed: 'Failed', unconfirmed: 'Unconfirmed',
} as const;

interface EmailDelivery {
  id: string;
  invoice_number: string;
  billing_number: string | null;
  invoice_numbers: string[] | null;
  recipient_email: string | null;
  sender_email: string | null;
  sender_name: string | null;
  status: keyof typeof statusLabels;
  detail: string | null;
  http_status: number | null;
  can_retry?: boolean;
  billed_at: string;
  updated_at: string;
}

@Component({
  selector: 'app-invoice-email-history',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, ErrorState, TablePager, TableSearch],
  template: `
    <app-card heading="Invoice email history" icon="inbox" [padded]="false">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-cr-line px-4 py-3">
        <app-table-search class="w-full sm:max-w-md" label="Search invoice email history"
          placeholder="Search invoice, email address or status" [value]="query().search"
          (valueChange)="search($event)" />
        <button type="button" class="rounded-control border border-cr-line px-3 py-2 text-sm font-semibold text-cr-blue hover:bg-cr-tint"
          (click)="refresh()">Refresh</button>
      </div>
      @if (retryResult(); as result) {
        <p class="px-4 pt-3 text-sm" [class.text-cr-red]="!result.ok" [attr.role]="result.ok ? 'status' : 'alert'">
          {{ result.message }}
        </p>
      }
      @if (error()) {
        <app-error-state message="Could not load invoice email history." (retry)="refresh()" />
      } @else if (page(); as result) {
        @if (result.data.length) {
          <div class="overflow-x-auto">
            <table class="w-full min-w-[840px] text-left text-[13px]" aria-label="Invoice email transactions">
              <thead class="bg-cr-tint/55 text-cr-ink-muted">
                <tr>
                  <th scope="col" class="px-4 py-3 font-semibold">Invoices</th>
                  <th scope="col" class="px-4 py-3 font-semibold">Recipient</th>
                  <th scope="col" class="px-4 py-3 font-semibold">Sender</th>
                  <th scope="col" class="px-4 py-3 font-semibold">Billed on</th>
                  <th scope="col" class="px-4 py-3 font-semibold">Last updated</th>
                  <th scope="col" class="px-4 py-3 font-semibold">Status</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-cr-line">
                @for (delivery of result.data; track delivery.id) {
                  <tr>
                    <td class="px-4 py-3 font-semibold">
                      @if (delivery.billing_number) { <div>{{ delivery.billing_number }}</div> }
                      @if (delivery.invoice_numbers; as numbers) {
                        @if (numbers.length > 1) {
                          <details>
                            <summary class="cursor-pointer text-cr-blue">{{ numbers.length }} invoices</summary>
                            <ul class="mt-1 font-normal">
                              @for (number of numbers; track number) { <li>{{ number }}</li> }
                            </ul>
                          </details>
                        } @else if (!delivery.billing_number) { {{ delivery.invoice_number }} }
                      } @else if (!delivery.billing_number) { {{ delivery.invoice_number }} }
                    </td>
                    <td class="break-all px-4 py-3">{{ delivery.recipient_email ?? '—' }}</td>
                    <td class="px-4 py-3">
                      @if (delivery.sender_email) {
                        @if (delivery.sender_name) { <div>{{ delivery.sender_name }}</div> }
                        <div class="break-all text-cr-ink-muted">{{ delivery.sender_email }}</div>
                      } @else { — }
                    </td>
                    <td class="px-4 py-3">{{ delivery.billed_at | date:'medium' }}</td>
                    <td class="px-4 py-3">{{ delivery.updated_at | date:'medium' }}</td>
                    <td class="px-4 py-3">
                      <span class="inline-block rounded-full bg-cr-tint px-2 py-0.5 text-xs font-semibold"
                        [class.text-cr-success]="delivery.status === 'sent'"
                        [class.text-cr-red]="delivery.status === 'failed'">{{ labels[delivery.status] }}</span>
                      @if (delivery.detail) {
                        <p class="mt-1 max-w-xs text-xs text-cr-ink-muted">
                          {{ delivery.detail }} @if (delivery.http_status) { (HTTP {{ delivery.http_status }}) }
                        </p>
                      }
                      @if (delivery.can_retry) {
                        <button type="button" [disabled]="retrying() !== null" (click)="retry(delivery)"
                          class="mt-1 text-xs font-semibold text-cr-blue hover:underline disabled:opacity-50">
                          {{ retrying() === delivery.id ? 'Queuing…' : 'Retry email' }}
                        </button>
                      }
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
          <app-table-pager [total]="total()" [index]="query().page - 1" [size]="query().per_page"
            (indexChange)="move($event)" (sizeChange)="resize($event)" />
        } @else {
          <p class="px-4 py-5 text-sm text-cr-ink-muted" role="status">
            {{ query().search ? 'No email transactions match your search.' : 'No invoice email transactions yet.' }}
          </p>
        }
      } @else {
        <p class="px-4 py-5 text-sm text-cr-ink-muted" role="status">Loading invoice email history…</p>
      }
    </app-card>
  `,
})
export class InvoiceEmailHistory {
  private readonly api = inject(ApiService);
  private readonly destroy = inject(DestroyRef);
  protected readonly labels = statusLabels;
  readonly customerId = input.required<string>();
  protected readonly query = linkedSignal(() => ({ customer_id: this.customerId(), page: 1, per_page: 10, search: '' }));
  protected readonly page = linkedSignal<Envelope<EmailDelivery[]> | null>(() => {
    this.customerId();
    return null;
  });
  protected readonly error = signal(false);
  protected readonly retrying = signal<string | null>(null);
  protected readonly retryResult = linkedSignal<{ ok: boolean; message: string } | null>(() => {
    this.customerId();
    return null;
  });

  constructor() {
    toObservable(this.query).pipe(switchMap((query) => {
      this.page.set(null);
      this.error.set(false);
      return timer(query.search ? 200 : 0).pipe(
        switchMap(() => this.api.envelope<EmailDelivery[]>('billing/email-history', query)),
        catchError(() => {
          this.error.set(true);
          return of(null);
        }),
      );
    }), takeUntilDestroyed()).subscribe((page) => this.page.set(page));
  }

  protected total(): number {
    return Number(this.page()?.meta?.['total'] ?? 0);
  }

  protected refresh(): void {
    this.query.update((query) => ({ ...query, page: 1 }));
  }

  protected search(search: string): void {
    this.query.update((query) => ({ ...query, search, page: 1 }));
  }

  protected move(index: number): void {
    this.query.update((query) => ({ ...query, page: index + 1 }));
  }

  protected resize(per_page: number): void {
    this.query.update((query) => ({ ...query, per_page, page: 1 }));
  }

  protected retry(delivery: EmailDelivery): void {
    if (this.retrying() !== null) return;
    const customerId = this.customerId();
    this.retrying.set(delivery.id);
    this.retryResult.set(null);
    this.api.post<EmailDelivery>(`billing/email-history/${delivery.id}/retry`, {})
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: () => {
          this.retrying.set(null);
          if (customerId !== this.customerId()) return;
          const count = delivery.invoice_numbers?.length ?? 1;
          this.retryResult.set({ ok: true, message: `Email queued for ${delivery.billing_number ?? (count > 1 ? `${count} invoices` : delivery.invoice_number)}.` });
          this.refresh();
        },
        error: (error) => {
          this.retrying.set(null);
          if (customerId !== this.customerId()) return;
          this.retryResult.set({ ok: false, message: error.error?.message ?? 'Could not retry the invoice email.' });
        },
      });
  }
}
