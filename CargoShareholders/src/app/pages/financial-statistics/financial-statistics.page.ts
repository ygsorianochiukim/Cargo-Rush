import { CurrencyPipe, DatePipe, PercentPipe } from '@angular/common';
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
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Icon } from '../../shared/icon';
import { ReportPeriodPicker, ReportRange } from '../../shared/report-period-picker';

type Balance = { currency: string; overdue_cents: number; not_overdue_cents: number };
type PaymentTotals = { currency: string; received_cents: number; paid_cents: number };
type ExpenseGroup = { label: string; amount_cents: number };
type Statistics = {
  today: string;
  range: ReportRange;
  receivables: Balance[];
  payables: Balance[];
  payments: PaymentTotals[];
  expenses: { currency: string; total_cents: number; groups: ExpenseGroup[] };
};
type Statistic = {
  id: 'receivables' | 'payables' | 'expenses' | 'payments';
  title: string;
  icon: string;
  totalLabel: string;
  total: number;
  empty: string;
  breakdown: { label: string; cents: number; overdue?: boolean }[];
  overdueShare?: number;
};

@Component({
  selector: 'app-financial-statistics',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CurrencyPipe, DatePipe, Icon, PercentPipe, ReportPeriodPicker, RouterLink],
  templateUrl: './financial-statistics.page.html',
  styleUrls: [
    '../../shared/report-controls.css',
    './financial-statistics.page.css',
    './financial-statistics-metrics.css',
  ],
})
export class FinancialStatisticsPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private requestedRange?: ReportRange;

  protected readonly report = signal<Statistics | null>(null);
  protected readonly currency = signal('PHP');
  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly loading = signal(false);
  protected readonly error = signal('');

  protected readonly currencies = computed(() => {
    const report = this.report();
    if (!report) return [];
    return [
      ...new Set([
        report.expenses.currency,
        ...[...report.receivables, ...report.payables, ...report.payments].map(
          (row) => row.currency,
        ),
      ]),
    ].sort();
  });

  protected readonly statistics = computed(() => {
    const report = this.report();
    if (!report) return [];
    const currency = this.currency();
    const payments = report.payments.find((row) => row.currency === currency);
    const expenses = report.expenses.currency === currency ? report.expenses : null;
    const statistics: Statistic[] = [
      this.balanceStatistic(
        'receivables',
        report.receivables.find((row) => row.currency === currency),
      ),
      this.balanceStatistic(
        'payables',
        report.payables.find((row) => row.currency === currency),
      ),
      {
        id: 'expenses',
        title: 'Expenses',
        icon: 'billing',
        totalLabel: 'Net posted expenses',
        total: expenses?.total_cents ?? 0,
        empty: expenses
          ? 'No posted expenses for this period.'
          : 'Expenses are reported in ' + report.expenses.currency + '.',
        breakdown: (expenses?.groups ?? [])
          .map((group) => ({ label: group.label, cents: group.amount_cents }))
          .sort((a, b) => Math.abs(b.cents) - Math.abs(a.cents)),
      },
      {
        id: 'payments',
        title: 'Payments',
        icon: 'trend',
        totalLabel: 'Net payments received',
        total: payments ? payments.received_cents - payments.paid_cents : 0,
        empty: 'No recorded payments for this period.',
        breakdown: payments
          ? [
              { label: 'Customer payments received', cents: payments.received_cents },
              { label: 'Supplier payments made', cents: payments.paid_cents },
            ]
          : [],
      },
    ];

    return statistics.map((statistic) => {
      const amounts = statistic.breakdown.map((item) => item.cents);
      const min = Math.min(0, ...amounts);
      const max = Math.max(0, ...amounts);
      const scale = max - min || 1;

      return {
        ...statistic,
        zero: (-min / scale) * 100,
        breakdown: statistic.breakdown.map((item) => ({
          ...item,
          offset: ((Math.min(item.cents, 0) - min) / scale) * 100,
          width: (Math.abs(item.cents) / scale) * 100,
        })),
      };
    });
  });

  constructor() {
    this.refresh();
  }

  protected applyRange(range: ReportRange): void {
    this.requestedRange = range;
    this.refresh();
  }

  protected refresh(): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.error.set('');
    this.api
      .get<Statistics>(
        'shareholders/financial-statistics',
        this.requestedRange ? { ...this.requestedRange } : undefined,
      )
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (report) => {
          this.report.set(report);
          this.from.set(report.range.from);
          this.to.set(report.range.to);
          if (!this.currencies().includes(this.currency()))
            this.currency.set(report.expenses.currency);
        },
        error: (error: HttpErrorResponse) =>
          this.error.set(
            error.status === 422
              ? 'Choose a start date on or before the end date. Both dates must be today or earlier.'
              : 'Financial statistics could not be loaded.',
          ),
      });
  }

  private balanceStatistic(
    id: 'receivables' | 'payables',
    balance: Balance | undefined,
  ): Statistic {
    const title = id === 'receivables' ? 'Receivables' : 'Payables';
    const total = balance ? balance.not_overdue_cents + balance.overdue_cents : 0;
    return {
      id,
      title,
      icon: id === 'receivables' ? 'inbox' : 'wallet',
      totalLabel: 'Total outstanding',
      total,
      overdueShare: balance && total > 0 ? balance.overdue_cents / total : undefined,
      empty: 'No open ' + id + ' in this currency.',
      breakdown: balance
        ? [
            { label: 'Not overdue', cents: balance.not_overdue_cents },
            { label: 'Overdue', cents: balance.overdue_cents, overdue: true },
          ]
        : [],
    };
  }
}
