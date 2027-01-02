import { Meaning } from '../../shared/meaning';
import { DecisionSupport } from './decision-support';
import { measures } from './period-insights';
import { DashboardSummary } from '../../shared/dashboard-summary';
import {
  CurrencyPipe,
  DatePipe,
  DecimalPipe,
  NgTemplateOutlet,
  PercentPipe,
} from '@angular/common';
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
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { FinancialChart } from '../../shared/financial-chart';
import { ReportPeriodPicker, ReportRange } from '../../shared/report-period-picker';
import { CashFlowBankAccountCard } from '../cash-flow/cash-flow-bank-account-card';
import { ShareRegister, ShareholderDashboard, Shareholding } from './shareholder-dashboard.model';

type DashboardPeriod = ReportRange | { cutoff: string };

@Component({
  selector: 'app-shareholder-overview',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    Meaning,
    DashboardSummary,
    DecisionSupport,
    Card,
    CashFlowBankAccountCard,
    CurrencyPipe,
    DatePipe,
    DecimalPipe,
    FinancialChart,
    FormsModule,
    NgTemplateOutlet,
    PercentPipe,
    ReportPeriodPicker,
    RouterLink,
  ],
  templateUrl: './overview.page.html',
  styleUrls: ['../../shared/report-controls.css', './overview.page.css'],
})
export class OverviewPage {
  private readonly api = inject(ApiService);
  private readonly identity = inject(IdentityService);
  private readonly destroyRef = inject(DestroyRef);
  private lastPeriod?: DashboardPeriod;

  protected readonly me = this.identity.me;
  protected readonly canEdit = computed(() => this.identity.can('company.manage'));
  protected readonly dashboard = signal<ShareholderDashboard | null>(null);
  protected readonly listedHoldings = computed(() => {
    const register = this.dashboard()?.share_register;
    return [
      ...(register?.holdings ?? []).map((holding) => ({ ...holding, purchased: false })),
      ...(register?.purchased_holdings ?? []).map((holding) => ({ ...holding, purchased: true })),
    ];
  });
  protected readonly displayedRange = computed(() => this.dashboard()?.income.range ?? null);
  protected readonly cutoffOptions = computed(() => {
    const report = this.dashboard();
    if (!report) return [];
    const { cutoff, recent_cutoffs } = report;
    return cutoff && !recent_cutoffs.some((range) => range.from === cutoff.from)
      ? [...recent_cutoffs, cutoff]
      : recent_cutoffs;
  });
  protected readonly today = signal('');
  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly editing = signal<{ name: string; shares: number | null }[] | null>(null);
  protected readonly saving = signal(false);
  protected readonly saveError = signal('');
  protected readonly saved = signal(false);

  protected readonly funds = computed(() => {
    const account = this.dashboard()?.cash_flow_account;
    const rows = [
      { label: 'Checking', value: account?.checking_balance_cents },
      { label: 'Cash on hand', value: account?.cash_on_hand_cents },
      { label: 'Savings', value: account?.savings_balance_cents },
      { label: 'COOP', value: account?.coop_balance_cents },
    ].flatMap(row => row.value == null ? [] : [{ label: row.label, value: row.value }]);
    const total = account?.company_fund_cents ?? (rows.length ? rows.reduce((sum, row) => sum + row.value, 0) : null);
    return { total, rows };
  });

  protected readonly metrics = computed(() => {
    const report = this.dashboard();
    if (!report) return [];

    const { income, previous } = report;
    return [
      {
        label: 'Revenue',
        value: income.revenue.total_cents,
        previous: previous.revenue_cents,
        detail: 'Money the company earned during these dates. Some customers may still owe part of it.',
      },
      {
        label: 'Expenses',
        value: income.expenses.total_cents,
        previous: previous.expenses_cents,
        detail: 'What it cost to run the business during these dates, including fuel, repairs and pay.',
      },
      {
        label: 'Receivables',
        opensReceivables: true,
        value: report.receivables_cents,
        previous: previous.receivables_cents,
        detail: 'Money customers still owed at the end of the period. Only invoices issued during these dates count.',
      },
      {
        label: 'Net income',
        value: income.net_income_cents,
        previous: previous.net_income_cents,
        margin: income.net_margin_pct,
        detail: 'Revenue minus expenses. A positive amount is profit. A negative amount is a loss. The margin shows how much of each peso earned was left after expenses.',
      },
    ];
  });

  protected readonly comparisonLabels = [...measures];
  protected readonly selectedMeasure = signal(3);
  protected readonly comparisonSeries = computed(() => [
    { label: 'Selected period', values: this.metrics().map((metric) => metric.value) },
    { label: 'Previous period', values: this.metrics().map((metric) => metric.previous) },
  ]);
  protected readonly billingRows = [
    ['billed_cents', 'Invoiced', 'The full amount billed to customers before they deduct any tax.'],
    ['collected_cents', 'Collected', 'Payments credited to customer invoices during these dates, including older invoices.'],
    ['supplier_payments_cents', 'Paid to suppliers', 'Payments credited to supplier bills during these dates.'],
  ] as const;
  protected readonly canSave = computed(
    () =>
      this.editing()?.every(
        (row) =>
          row.name.trim().length > 0 &&
          row.shares !== null &&
          Number.isInteger(row.shares) &&
          row.shares >= 1 &&
          row.shares <= 1_000_000_000_000,
      ) ?? false,
  );

  constructor() {
    const params = inject(ActivatedRoute).snapshot.queryParamMap;
    const from = params.get('from');
    const to = params.get('to');
    this.load(from && to ? { from, to } : undefined);
  }

  protected selectCutoff(cutoff: string): void {
    if (cutoff) this.load({ cutoff });
  }

  protected retry(): void {
    this.load(this.lastPeriod);
  }

  protected refresh(): void {
    this.load(this.lastPeriod);
  }

  protected editRegister(register: ShareRegister): void {
    this.saved.set(false);
    this.saveError.set('');
    this.editing.set(register.holdings.map((holding) => ({ ...holding })));
    if (register.holdings.length === 0) this.addHolding();
  }

  protected cancelEdit(): void {
    this.editing.set(null);
    this.saveError.set('');
  }

  protected addHolding(): void {
    this.editing.update((rows) => rows && [...rows, { name: '', shares: null }]);
  }

  protected updateHolding(
    index: number,
    update: Partial<{ name: string; shares: number | null }>,
  ): void {
    this.editing.update(
      (rows) => rows?.map((row, i) => (i === index ? { ...row, ...update } : row)) ?? null,
    );
  }

  protected removeHolding(index: number): void {
    this.editing.update((rows) => rows?.filter((_, i) => i !== index) ?? null);
  }

  protected saveRegister(): void {
    const report = this.dashboard();
    const rows = this.editing();
    if (!report || !rows || !this.canSave() || this.saving()) return;

    const holdings: Shareholding[] = rows.map((row) => ({
      name: row.name.trim(),
      shares: row.shares!,
    }));
    this.saving.set(true);
    this.saveError.set('');
    this.api
      .put<ShareRegister>('shareholders/register', {
        version: report.share_register.version,
        holdings,
      })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.saving.set(false)),
      )
      .subscribe({
        next: (register) => {
          this.dashboard.update((current) =>
            current && register.version >= current.share_register.version
              ? { ...current, share_register: register }
              : current,
          );
          this.editing.set(null);
          this.saved.set(true);
        },
        error: (error: HttpErrorResponse) => {
          this.saveError.set(
            error.status === 409
              ? 'Someone else updated the share register. Cancel editing, then refresh the dashboard before making changes.'
              : error.status === 422
                ? 'Check the shareholder names and enter a positive whole number of shares for each holder.'
                : 'The share register could not be saved. Please try again.',
          );
        },
      });
  }

  protected load(period?: DashboardPeriod): void {
    if (this.loading() || this.editing()) return;
    this.lastPeriod = period;
    this.error.set('');
    this.saved.set(false);
    this.loading.set(true);
    this.api
      .get<ShareholderDashboard>('shareholders/dashboard', period && { ...period })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (report) => {
          this.dashboard.set(report);
          this.today.set(report.today);
          this.from.set(report.income.range.from);
          this.to.set(report.income.range.to);
        },
        error: (error: HttpErrorResponse) => {
          this.error.set(
            error.status === 422
              ? 'Choose a start date on or before the end date. Both dates must be today or earlier.'
              : 'The shareholder dashboard could not be loaded. Please try again.',
          );
        },
      });
  }
}
