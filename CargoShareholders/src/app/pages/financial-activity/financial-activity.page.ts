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
import { ActivatedRoute, Router } from '@angular/router';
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
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private pending?: Subscription;
  private lastRange?: ReportRange;
  private readonly receivablesRange = signal<ReportRange | null>(null);
  private requestedPage = 1;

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
  protected readonly receivablesCutoff = computed(
    () => this.type() === 'receivables' && this.receivablesRange() !== null,
  );
  protected readonly showPeriod = computed(() => this.dated() || this.receivablesCutoff());
  protected readonly recordHeading = computed(() =>
    this.receivablesCutoff() ? 'Open receivables issued in this cutoff' : this.view().heading,
  );
  protected readonly activity = signal<FinancialActivity | null>(null);
  protected readonly pageSizes = [10, 25, 50] as const;
  protected readonly pageSize = signal<number>(this.pageSizes[0]);
  protected readonly pages = computed(() => {
    const { page = 1, last_page: last = 1 } = this.activity() ?? {};
    if (last <= 7) return Array.from({ length: last }, (_, index) => index + 1);
    if (page <= 4) return [1, 2, 3, 4, 5, 'after', last];
    if (page >= last - 3) return [1, 'before', last - 4, last - 3, last - 2, last - 1, last];
    return [1, 'before', page - 1, page, page + 1, 'after', last];
  });
  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly autoRefreshFailed = signal(false);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((params) => {
      const from = params.get('from');
      const to = params.get('to');
      this.receivablesRange.set(from && to ? { from, to } : null);
      this.type.set('receivables');
      this.activity.set(null);
      this.autoRefreshFailed.set(false);
      this.load();
    });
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
    if (this.receivablesCutoff()) {
      this.router.navigate([], {
        relativeTo: this.route,
        queryParams: { ...range },
        replaceUrl: true,
      });
      return;
    }
    this.lastRange = range;
    this.load();
  }

  protected changePageSize(value: string): void {
    this.pageSize.set(Number(value));
    this.load();
  }

  protected goToPage(page: number): void {
    if (!this.loading() && page !== this.activity()?.page) this.load(page);
  }

  protected refresh(): void {
    this.load(this.requestedPage);
  }

  private load(page = 1, background = false): void {
    if (background && this.pending && !this.pending.closed) return;
    this.pending?.unsubscribe();
    if (!background) {
      this.requestedPage = page;
      this.error.set('');
      this.loading.set(true);
    }
    this.pending = this.api
      .get<FinancialActivity>('shareholders/financial-activity', {
        type: this.type(),
        page,
        per_page: this.pageSize(),
        ...(this.dated()
          ? this.lastRange
          : this.receivablesCutoff()
            ? this.receivablesRange()
            : null),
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
          this.requestedPage = report.page;
          this.autoRefreshFailed.set(false);
          if (this.showPeriod() && (!background || !dateInputsEdited)) {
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
