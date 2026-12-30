import { PayrollRequestDialog } from '../../shared/payroll-request-dialog';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, finalize, forkJoin, of, startWith, switchMap } from 'rxjs';

import { PayPeriodOption } from '../../models/hr/payroll.model';
import { accountLabels, FundRelease } from '../../models/finance/cash-flow-source.model';
import type { PayrollFundRequest } from '../../services/hr/payroll.service';
import { ApiService } from '../../services/shared/api.service';
import { cutoffRange } from '../../shared/billing-cutoff';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { ErrorState, SkeletonRows } from '../../shared/states';

const path = 'finance/fund-releases';

@Component({
  selector: 'app-fund-releases',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [PayrollRequestDialog, Card, ErrorState, SkeletonRows],
  template: `
    <app-card heading="Approved for release" icon="wallet">
      <div class="mb-4 flex flex-wrap items-end gap-3">
        <label class="grid gap-1 text-sm font-semibold">Month
          <input type="month" class="rounded-control border border-cr-line p-2" [disabled]="busy()"
            [value]="month() || loadedMonth()" (change)="month.set($any($event.target).value)" />
        </label>
        <label class="grid gap-1 text-sm font-semibold">Payroll cutoff
          <select class="rounded-control border border-cr-line p-2" [disabled]="busy() || !period()"
            [value]="period()?.start ?? ''" (change)="selectedStart.set($any($event.target).value)">
            @for (item of periods(); track item.start) {
              <option [value]="item.start" [selected]="item.start === period()?.start">{{ cutoffRange(item.start, item.end) }}</option>
            }
          </select>
        </label>
        <button type="button" class="rounded-control border border-cr-line px-3 py-2 text-sm" [disabled]="busy()" (click)="refresh()">Refresh</button>
      </div>
      @if (feedback()) { <p role="status" class="mb-3 text-sm text-cr-success">{{ feedback() }}</p> }
      @if (error()) { <p role="alert" class="mb-3 text-sm text-cr-red">{{ error() }}</p> }
      @if (data() === false) {
        <app-error-state message="Could not load approved releases or payroll cutoffs." (retry)="refresh()" />
      } @else if (!data()) {
        <app-skeleton-rows />
      } @else {
        @for (row of rows(); track row.id) {
          <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-cr-line py-3 text-sm last:border-0">
          <div class="min-w-0 flex-1">
            <p class="break-words font-semibold">{{ row.employee ? row.employee.first_name + ' ' + row.employee.last_name : row.requester.name }}</p>
            <p class="text-xs text-cr-ink-muted">{{ row.kind === 'loan' ? 'Loan' : 'Cash advance' }}</p>
          </div>
          <strong class="cr-num whitespace-nowrap">{{ fmt.pesos(row.amount_cents) }}</strong>
          <button type="button" class="rounded-control border border-cr-line px-3 py-2 font-semibold text-cr-blue hover:bg-cr-tint"
            [disabled]="busy() || !period()" (click)="error.set(''); selectedRequest.set(row)">Release funds</button>
        </div>
        } @empty { <p class="text-sm text-cr-ink-muted">No approved cash advances or loans are waiting for release.</p> }
      }
    </app-card>
    @if (selectedRequest(); as row) {
      <app-payroll-request-dialog [request]="row" [period]="period()" [busy]="busy()" [error]="error()"
        (dismissed)="selectedRequest.set(null)" (confirmed)="release(row, $event)" />
    }
  `,
})
export class FundReleasesPage {
  private readonly api = inject(ApiService);
  protected readonly selectedRequest = signal<PayrollFundRequest | null>(null);
  private readonly destroy = inject(DestroyRef);
  protected readonly month = signal('');
  protected readonly selectedStart = signal('');
  private readonly version = signal(0);
  protected readonly busy = signal(false);
  protected readonly feedback = signal('');
  protected readonly error = signal('');
  protected readonly fmt = fmt;
  protected readonly cutoffRange = cutoffRange;
  protected readonly data = toSignal(toObservable(computed(() => ({ month: this.month(), version: this.version() }))).pipe(
    switchMap(({ month }) => forkJoin({
      rows: this.api.get<PayrollFundRequest[]>(path),
      periods: this.api.envelope<PayPeriodOption[]>(path + '/periods', month ? { month } : {}),
    }).pipe(startWith(null), catchError(() => of(false as const)))),
  ));
  protected readonly rows = computed(() => { const data = this.data(); return data ? data.rows : []; });
  protected readonly periods = computed(() => { const data = this.data(); return data ? data.periods.data : []; });
  protected readonly loadedMonth = computed(() => { const data = this.data(); return data ? String(data.periods.meta?.['month'] ?? '') : ''; });
  protected readonly period = computed(() => this.periods().find(item => item.start === this.selectedStart())
    ?? this.periods().find(item => item.suggested) ?? this.periods().at(0));

  protected refresh(): void { this.version.update(n => n + 1); }

  protected release(row: PayrollFundRequest, payment: FundRelease): void {
    const period = this.period();
    if (this.busy() || !period) return;
    this.feedback.set('');
    this.error.set('');
    this.busy.set(true);
    this.api.postVoid(path + '/' + row.id + '/release', {
      from: period.start, to: period.end, ...payment,
    }).pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
      next: () => {
        this.selectedRequest.set(null);
        this.feedback.set(fmt.pesos(row.amount_cents) + ' released from ' + accountLabels[payment.funding_source]
          + ' · ' + payment.budget_subcategory + '. Reference ' + payment.payment_reference + '.');
        this.refresh();
      },
      error: response => {
        this.error.set(response.error?.message ?? 'Could not record the release.');
        if (response.status === 409) { this.selectedRequest.set(null); this.refresh(); }
      },
    });
  }
}
