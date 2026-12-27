import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable } from '@angular/core/rxjs-interop';
import { catchError, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { allPages } from '../../services/shared/all-pages';
import { ApiService } from '../../services/shared/api.service';
import { cutoffDate } from '../../shared/billing-cutoff';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { TableView } from '../../shared/table-view';

interface FuelRow {
  date: string;
  cdo_cents: number;
  butuan_cents: number;
}

interface Review {
  customer_id?: string | null;
  id: string;
  cutoff_start: string;
  filename: string;
  status: 'pending' | 'approved' | 'dismissed';
  rows: FuelRow[];
  created_at: string;
  approved_at: string | null;
  changes_count: number;
}

interface FuelChange {
  id: string;
  created_at: string;
  trip_reference: string;
  invoice_number: string;
  trip_date: string;
  market: string;
  diesel_cents: number;
  previous_trip_price_cents: number;
  new_trip_price_cents: number;
  previous_invoice_cents: number;
  new_invoice_cents: number;
}

@Component({
  selector: 'app-billing-fuel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, TableView],
  template: `
    <app-card heading="Fuel pricing changes" icon="calendar">
      @if (cutoff(); as date) {
        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
          <span>Cutoff starting {{ cutoffDate(date) }}</span>
          <button type="button" class="rounded-control border border-cr-line px-3 py-1.5 font-semibold text-cr-blue"
            [disabled]="busy()" (click)="showAll.emit()">Show all cutoffs</button>
        </div>
      }
      @if (error(); as message) {
        <p role="alert" class="mb-3 text-sm text-cr-red">{{ message }}</p>
      }
      @if (reapplyResult(); as message) {
        <p role="status" class="mb-3 text-sm text-cr-ink">{{ message }}</p>
      }
      @if (reviews(); as list) {
        @if (!list.length) {
          @if (!error()) {
            <p class="text-sm text-cr-ink-muted">{{ cutoff() ? 'No fuel images submitted for this cutoff.' : 'No fuel images submitted yet.' }}</p>
          }
        }
        <app-table-view #uploads [rows]="list" [fields]="['filename', 'cutoff_start', 'status', 'created_at', 'approved_at']" label="Search fuel reviews">
        @for (review of uploads.page(); track review.id) {
          <div class="border-b border-cr-line py-3 last:border-0">
            <button type="button" class="flex w-full flex-wrap items-center justify-between gap-2 text-left"
              [attr.aria-expanded]="selected()?.id === review.id" (click)="select(review)">
              <span class="text-sm font-semibold text-cr-blue">{{ review.filename }}</span>
              <span class="text-xs text-cr-ink-muted">Cutoff starting {{ cutoffDate(review.cutoff_start) }} · {{ fmt.dateTime(review.approved_at ?? review.created_at) }} · <span class="capitalize">{{ review.status }}</span> · {{ review.changes_count }} {{ review.changes_count === 1 ? 'price change' : 'price changes' }}</span>
            </button>
            @if (selected()?.id === review.id) {
              <div class="overflow-x-auto">
                <table class="mt-3 w-full min-w-72 text-left text-sm">
                  <thead><tr class="border-b border-cr-line">
                    <th scope="col" class="cr-th px-2 py-2">Date</th>
                    <th scope="col" class="cr-th px-2 py-2">CDO (₱/L)</th>
                    <th scope="col" class="cr-th px-2 py-2">Butuan (₱/L)</th>
                  </tr></thead>
                  <tbody>
                    @for (row of rows(); track row.date; let index = $index) {
                      <tr class="border-b border-cr-line/60">
                        <td class="px-2 py-1.5">{{ fmt.date(row.date) }}</td>
                        @for (market of markets; track market.key) {
                          <td class="px-2 py-1.5">
                            @if (review.status === 'pending' && canManage()) {
                              <input type="text" moneyInput #price="moneyInput" min="0.01" step="0.01" max="1000"
                                [moneyValue]="row[market.key] / 100"
                                [attr.aria-label]="market.label + ' diesel price for ' + row.date"
                                class="w-24 rounded-control border border-cr-line px-2 py-1.5"
                                (moneyCommit)="updatePrice(index, market.key, price.valueAsNumber)" />
                            } @else {
                              {{ fmt.pesos(row[market.key]) }}
                            }
                          </td>
                        }
                      </tr>
                    }
                  </tbody>
                </table>
              </div>
              @if (review.status === 'pending' && canManage()) {
                <p class="mt-3 text-xs text-cr-ink-muted">Verify the prices before approval. Eligible trips use the CDO price for their trip date.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                  <button type="button" class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50"
                    [disabled]="busy()" (click)="resolve(review, 'approve')">Approve and apply</button>
                  <button type="button" class="rounded-control border border-cr-line px-3 py-2 text-sm font-semibold"
                    [disabled]="busy()" (click)="resolve(review, 'dismiss')">Dismiss</button>
                </div>
              } @else if (review.status === 'approved' && canManage()) {
                <button type="button" class="mt-3 rounded-control border border-cr-line px-3 py-2 text-sm font-semibold text-cr-blue"
                  [disabled]="busy()" (click)="reapply(review)">Reapply approved prices for this cutoff</button>
              }
              @if (changes(); as items) {
                @if (items.length) {
                  <app-table-view #history [rows]="items" [fields]="['trip_reference', 'invoice_number', 'market', 'trip_date', 'created_at']" label="Search fuel price changes">
                    <div class="overflow-x-auto">
                      <table class="w-full min-w-[670px] text-left text-sm" aria-label="Fuel price changes">
                        <thead><tr class="border-b border-cr-line">
                          <th scope="col" class="cr-th px-2 py-2">Trip and invoice</th>
                          <th scope="col" class="cr-th px-2 py-2">Trip date</th>
                          <th scope="col" class="cr-th px-2 py-2">Adjusted on</th>
                          <th scope="col" class="cr-th px-2 py-2">Diesel</th>
                          <th scope="col" class="cr-th px-2 py-2">Trip price</th>
                          <th scope="col" class="cr-th px-2 py-2">Invoice total</th>
                        </tr></thead>
                        <tbody class="divide-y divide-cr-line">
                          @for (item of history.page(); track item.id) {
                            <tr>
                              <td class="px-2 py-2">{{ item.trip_reference }}<span class="block text-xs text-cr-ink-muted">{{ item.invoice_number }}</span></td>
                              <td class="px-2 py-2">{{ cutoffDate(item.trip_date) }}</td>
                              <td class="px-2 py-2">{{ fmt.dateTime(item.created_at) }}</td>
                              <td class="px-2 py-2">{{ item.market === 'cdo' ? 'CDO' : 'Butuan' }} · {{ fmt.pesos(item.diesel_cents) }}/L</td>
                              <td class="px-2 py-2">{{ fmt.pesos(item.previous_trip_price_cents) }} → {{ fmt.pesos(item.new_trip_price_cents) }}</td>
                              <td class="px-2 py-2">{{ fmt.pesos(item.previous_invoice_cents) }} → {{ fmt.pesos(item.new_invoice_cents) }}</td>
                            </tr>
                          }
                        </tbody>
                      </table>
                    </div>
                  </app-table-view>
                } @else {
                  <p class="mt-3 text-sm text-cr-ink-muted">No invoice amounts changed. Eligible trips use the approved CDO price for their trip date. A zone’s fuel rule can return the same rate.</p>
                }
              } @else if (review.status === 'approved' && !error()) {
                <p role="status" class="mt-3 text-sm text-cr-ink-muted">Loading trip price changes…</p>
              }
            }
          </div>
        }
        </app-table-view>
      } @else {
        <p class="text-sm text-cr-ink-muted">Loading fuel reviews…</p>
      }
    </app-card>
  `,
})
export class BillingFuel {
  readonly customerId = input<string | null>(null);
  readonly cutoff = input<string | null>(null);
  readonly initialReviewId = input<string | null>(null);
  readonly canManage = input(false);
  readonly applied = output<void>();
  readonly showAll = output<void>();
  readonly busy = signal(false);

  private readonly api = inject(ApiService);
  private readonly destroy = inject(DestroyRef);
  protected readonly fmt = fmt;
  protected readonly cutoffDate = cutoffDate;
  protected readonly reviews = signal<Review[] | null>(null);
  protected readonly selected = signal<Review | null>(null);
  protected readonly rows = signal<FuelRow[]>([]);
  protected readonly changes = signal<FuelChange[] | null>(null);
  protected readonly error = signal('');
  protected readonly reapplyResult = signal('');
  private readonly reload = signal(0);
  private restoreReviewId: string | null = null;
  protected readonly markets = [{ key: 'cdo_cents', label: 'CDO' }, { key: 'butuan_cents', label: 'Butuan' }] as const;

  constructor() {
    toObservable(this.customerId).pipe(takeUntilDestroyed()).subscribe(() => this.reapplyResult.set(''));
    toObservable(computed(() => ({ customerId: this.customerId(), cutoff: this.cutoff(), reload: this.reload() }))).pipe(switchMap(({ cutoff, customerId }) => {
      this.selected.set(null);
      this.error.set('');
      return allPages((page) => this.api.envelope<Review[]>('billing/fuel-reviews', { ...page, customer_id: customerId ?? undefined, cutoff: cutoff ?? undefined })).pipe(
        catchError(() => {
          this.error.set('Could not load fuel pricing history.');
          return of([]);
        }),
        startWith(null),
      );
    }), takeUntilDestroyed()).subscribe((list) => {
      this.reviews.set(list);
      if (!list) return;
      const restored = list.find((item) => item.id === this.restoreReviewId);
      this.restoreReviewId = null;
      const review = list.find((item) => item.id === this.initialReviewId()) ?? list[0];
      if (restored) this.select(restored);
      else if (this.cutoff() && review) this.select(review);
    });

    toObservable(this.selected).pipe(switchMap((review) => review?.status === 'approved'
      ? allPages((page) => this.api.envelope<FuelChange[]>(`billing/fuel-reviews/${review.id}/changes`, page)).pipe(
          catchError(() => {
            this.error.set('Could not load trip price changes.');
            return of(null);
          }),
          startWith(null),
        )
      : of(null)), takeUntilDestroyed()).subscribe((items) => this.changes.set(items));
  }

  protected select(review: Review): void {
    if (this.busy()) return;
    this.error.set('');
    this.changes.set(null);
    this.rows.set(review.rows);
    this.selected.set(this.selected()?.id === review.id ? null : review);
  }

  protected updatePrice(index: number, market: 'cdo_cents' | 'butuan_cents', pesos: number): void {
    this.rows.update((rows) => rows.map((row, position) => position === index ? { ...row, [market]: Math.round(pesos * 100) } : row));
  }

  protected reapply(review: Review): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    this.reapplyResult.set('');
    this.api.post<{ changes_count: number }>('billing/fuel-reviews/reapply', { cutoff: review.cutoff_start, customer_id: review.customer_id ?? undefined })
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: ({ changes_count: count }) => {
          this.busy.set(false);
          this.reapplyResult.set(count ? `Updated ${count} ${count === 1 ? 'invoice' : 'invoices'}.` : 'No invoice prices changed.');
          this.restoreReviewId = review.id;
          this.reload.update((version) => version + 1);
          this.applied.emit();
        },
        error: (error) => {
          this.busy.set(false);
          this.error.set(error.error?.message ?? 'Could not reapply approved fuel prices.');
        },
      });
  }

  protected resolve(review: Review, action: 'approve' | 'dismiss'): void {
    const rows = this.rows();
    if (action === 'approve' && rows.some((row) => this.markets.some(({ key }) => !(row[key] > 0 && row[key] <= 100000)))) {
      this.error.set('Enter a valid price for each market and date.');
      return;
    }

    this.busy.set(true);
    this.error.set('');
    this.api.post<Review>(`billing/fuel-reviews/${review.id}`, { action, ...(action === 'approve' ? { rows } : {}) })
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: (saved) => {
          this.busy.set(false);
          if (this.selected()?.id === review.id) {
            this.reviews.update((list) => list?.map((item) => item.id === saved.id ? { ...item, ...saved } : item) ?? null);
            this.rows.set(saved.rows);
            this.selected.set(saved);
          }
          if (action === 'approve') this.applied.emit();
        },
        error: (error) => {
          this.busy.set(false);
          this.error.set(error.error?.message ?? 'Could not update the fuel review.');
        },
      });
  }
}
