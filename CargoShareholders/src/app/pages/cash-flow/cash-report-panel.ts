import { Meaning } from '../../shared/meaning';
import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  input,
  output,
  signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { FinancialChart } from '../../shared/financial-chart';
import {
  CashFlowView,
  BudgetCashOutflow,
  CashReport,
  CashReportDraft,
  MonthField,
  WeekField,
  monthlyFields,
  summarizeCash,
  cashExplanations,
  weeklyFields,
} from './cash-report';

const monthLabel = new Intl.DateTimeFormat('en-PH', {
  month: 'short',
  year: 'numeric',
  timeZone: 'UTC',
});
const weekLabel = new Intl.DateTimeFormat('en-PH', {
  month: 'short',
  day: 'numeric',
  timeZone: 'UTC',
});

@Component({
  selector: 'app-cash-report-panel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Meaning, MoneyInput, Card, FinancialChart, CurrencyPipe, DatePipe, FormsModule],
  templateUrl: './cash-report-panel.html',
  styleUrls: ['../../shared/report-controls.css', './cash-report-panel.css'],
})
export class CashReportPanel {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  readonly report = input<CashReport | null>(null);
  readonly budgetDisbursements = input<BudgetCashOutflow[]>([]);
  readonly view = input.required<CashFlowView>();
  readonly canPublish = input.required<boolean>();
  readonly published = output<CashReport>();
  readonly refreshRequested = output<void>();

  protected readonly heading = computed(
    () =>
      ({
        overview: 'Cash flow and reserve',
        monthly: 'Monthly cash and unpaid balances',
        outlook: 'Cash forecast and collection delay',
      })[this.view()],
  );

  protected readonly monthly = Object.entries(monthlyFields) as [MonthField, string][];
  protected readonly weekly = Object.entries(weeklyFields) as [WeekField, string][];
  protected readonly data = computed(() => {
    const report = this.report();
    return report ? summarizeCash(report, this.budgetDisbursements()) : null;
  });
  protected readonly monthRows = [
    ['opening', 'Cash at start'],
    ['operations', 'Cash from day-to-day operations'],
    ['equipment', 'Fleet and equipment cash flow'],
    ['funding', 'Funding, loan repayments and dividends'],
    ['change', 'Net change in cash'],
    ['closing', 'Cash left at month-end'],
  ] as const;
  protected readonly collectionRows = [
    'invoices_issued',
    'customer_receipts',
    'customer_unpaid',
    'customer_overdue',
    'supplier_unpaid',
    'supplier_overdue',
  ] as const;
  protected readonly outlookRows = [
    ['onSchedule', 'Cash left if collections arrive on schedule'],
    ['delayed', 'Cash left if Week 1 collection is delayed'],
  ] as const;
  protected readonly monthlyFields = monthlyFields;
  protected readonly draft = signal<CashReportDraft | null>(null);
  protected readonly saving = signal(false);
  protected readonly saveError = signal('');
  protected readonly saved = signal(false);
  protected readonly charts = computed(() => {
    const cash = this.data();
    if (!cash) return null;
    return {
      explanations: cashExplanations(cash, this.report()!.reserve),
      monthLabels: cash.months.map(({ month }) =>
        monthLabel.format(new Date(`${month}-01T00:00:00Z`)),
      ),
      months: [{ label: 'Month-end cash', values: cash.months.map(({ closing }) => closing) }],
      weekLabels: cash.weeks.map(({ ending }) => weekLabel.format(ending)),
      forecast: [
        { label: 'On schedule', values: cash.weeks.map(({ onSchedule }) => onSchedule) },
        { label: 'Payment delayed', values: cash.weeks.map(({ delayed }) => delayed) },
      ],
    };
  });

  protected edit(): void {
    const report = this.report();
    const pesos = (value: number) => value / 100;
    this.saved.set(false);
    this.saveError.set('');
    this.draft.set({
      version: report?.version ?? 0,
      reserve: report ? pesos(report.reserve) : null,
      delayed_receipt: report ? pesos(report.delayed_receipt) : null,
      first_week_ending: report?.first_week_ending ?? '',
      months: [0, 1].map((i) => ({
        ...this.mapAmounts(this.monthly, (key) => (report ? pesos(report.months[i][key]) : null)),
        month: report?.months[i].month ?? '',
      })),
      weeks: [0, 1, 2, 3].map((i) =>
        this.mapAmounts(this.weekly, (key) => (report ? pesos(report.weeks[i][key]) : null)),
      ),
    });
  }

  protected publish(draft: CashReportDraft, form: HTMLFormElement): void {
    if (!this.canPublish() || this.saving() || !form.reportValidity()) return;
    const cents = (value: number | null) => (value === null ? null : Math.round(value * 100));
    this.saving.set(true);
    this.saveError.set('');
    this.api
      .put<CashReport>('shareholders/cash-report', {
        ...draft,
        reserve: cents(draft.reserve),
        delayed_receipt: cents(draft.delayed_receipt),
        months: draft.months.map((month) => ({
          ...this.mapAmounts(this.monthly, (key) => cents(month[key])),
          month: month.month,
        })),
        weeks: draft.weeks.map((week) => this.mapAmounts(this.weekly, (key) => cents(week[key]))),
      })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.saving.set(false)),
      )
      .subscribe({
        next: (report) => {
          this.published.emit(report);
          this.draft.set(null);
          this.saved.set(true);
        },
        error: (error: HttpErrorResponse) => {
          const validation = Object.values(error.error?.errors ?? {})
            .flat()
            .find((message) => typeof message === 'string');
          this.saveError.set(
            error.status === 409
              ? 'Someone published a newer report. Cancel editing and refresh Cash Flow before trying again.'
              : error.status === 422 && typeof validation === 'string'
                ? validation
                : 'The cash flow report could not be published. Try again.',
          );
        },
      });
  }

  private mapAmounts<K extends string>(
    fields: [K, string][],
    transform: (key: K) => number | null,
  ) {
    return Object.fromEntries(fields.map(([key]) => [key, transform(key)])) as Record<
      K,
      number | null
    >;
  }
}
