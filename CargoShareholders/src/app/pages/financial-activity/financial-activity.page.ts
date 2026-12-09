import { DatePipe, DecimalPipe, DOCUMENT } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subscription, finalize, timer } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { ReportPeriodPicker, ReportRange } from '../../shared/report-period-picker';
import { FinancialActivity, FinancialRecordType } from './financial-activity.model';

@Component({
  selector: 'app-financial-activity',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe, ReportPeriodPicker],
  templateUrl: './financial-activity.page.html',
  styleUrls: ['../../shared/report-controls.css', './financial-activity.page.css'],
})
export class FinancialActivityPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly document = inject(DOCUMENT);
  private pending?: Subscription;
  private lastRange?: ReportRange;

  protected readonly views = {
    receivables: { label: 'Receivables', heading: 'Open receivables', date: 'Issued' },
    payables: { label: 'Payables', heading: 'Open payables', date: 'Recorded' },
    expenses: { label: 'Expenses', heading: 'Posted expense records', date: 'Posting date' },
    payments: { label: 'Payments', heading: 'Payment records', date: 'Payment date' },
  } as const;
  protected readonly types = Object.keys(this.views) as FinancialRecordType[];
  protected readonly type = signal<FinancialRecordType>('receivables');
  protected readonly view = computed(() => this.views[this.type()]);
  protected readonly dated = computed(
    () => this.type() === 'expenses' || this.type() === 'payments',
  );
  protected readonly activity = signal<FinancialActivity | null>(null);
  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly autoRefreshFailed = signal(false);

  constructor() {
    this.load();
    timer(120_000, 120_000)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        const report = this.activity();
        if (this.document.visibilityState === 'visible' && report && !this.error()) {
          this.load(report.page, true);
        }
      });
  }

  protected select(type: FinancialRecordType): void {
    if (type === this.type()) return;
    this.type.set(type);
    this.activity.set(null);
    this.autoRefreshFailed.set(false);
    this.load();
  }

  protected applyRange(range: ReportRange): void {
    this.lastRange = range;
    this.load();
  }

  protected refresh(): void {
    this.load(this.activity()?.page ?? 1);
  }

  protected load(page = 1, background = false): void {
    if (background && this.pending && !this.pending.closed) return;
    this.pending?.unsubscribe();
    if (!background) {
      this.error.set('');
      this.loading.set(true);
    }
    this.pending = this.api
      .get<FinancialActivity>('shareholders/financial-activity', {
        type: this.type(),
        page,
        ...(this.dated() ? this.lastRange : undefined),
      })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (report) => {
          const prior = this.activity()?.range;
          const dateInputsEdited = prior && (prior.from !== this.from() || prior.to !== this.to());
          this.activity.set(report);
          this.autoRefreshFailed.set(false);
          if (this.dated() && (!background || !dateInputsEdited)) {
            this.from.set(report.range.from);
            this.to.set(report.range.to);
          }
        },
        error: (error: HttpErrorResponse) => {
          if (background) {
            this.autoRefreshFailed.set(true);
            return;
          }
          this.error.set(
            error.status === 422
              ? 'Choose a start date on or before the end date. Both dates must be today or earlier.'
              : 'Financial records could not be loaded. Try again.',
          );
        },
      });
  }
}
