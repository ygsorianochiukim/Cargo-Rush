import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  signal,
} from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { filter, finalize, take } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { CashFlowBankAccount } from './cash-flow-bank-account';
import { CashFlowBankAccountCard } from './cash-flow-bank-account-card';
import { CashFlowHistory } from './cash-flow-history';
import { BudgetCashOutflow, CashReport, budgetFundingSources } from './cash-report';
import { CurrencyPipe } from '@angular/common';
import { CashReportPanel } from './cash-report-panel';

@Component({
  selector: 'app-cash-flow',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CashFlowBankAccountCard, CashFlowHistory, CashReportPanel, CurrencyPipe, RouterLink],
  templateUrl: './cash-flow.page.html',
  styleUrl: '../../shared/report-controls.css',
})
export class CashFlowPage {
  private readonly api = inject(ApiService);
  private readonly identity = inject(IdentityService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });

  protected readonly views = [
    { id: 'overview', label: 'Shareholder View' },
    { id: 'monthly', label: 'Monthly Cash' },
    { id: 'outlook', label: '4-Week Outlook' },
    { id: 'history', label: 'Fund history' },
  ] as const;
  protected readonly view = computed(
    () => this.views.find(({ id }) => id === this.params().get('view'))?.id ?? 'overview',
  );
  protected readonly canPublish = computed(() => this.identity.can('company.manage'));
  protected readonly report = signal<CashReport | null>(null);
  protected readonly budgetDisbursements = signal<BudgetCashOutflow[]>([]);
  protected readonly budgetTotals = computed(() => Object.entries(budgetFundingSources).map(([key, label]) => ({
    label,
    cents: this.budgetDisbursements().reduce((sum, row) => row.source === key ? sum + row.amount_cents : sum, 0),
  })));
  protected readonly cashFlowAccount = signal<CashFlowBankAccount | null>(null);
  protected readonly canEditCashFlowAccount = signal(false);
  protected readonly loading = signal(false);
  protected readonly loadFailed = signal(false);

  constructor() {
    this.route.queryParamMap.pipe(
      filter(params => params.get('view') !== 'history'),
      take(1),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(() => this.load());
  }

  protected load(): void {
    this.loadFailed.set(false);
    this.loading.set(true);
    this.api
      .get<{
        report: CashReport | null;
        budget_disbursements?: BudgetCashOutflow[];
        cash_flow_account: CashFlowBankAccount | null;
        can_edit_cash_flow_account: boolean;
      }>('shareholders/cash-report')
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: ({ report, cash_flow_account, can_edit_cash_flow_account, budget_disbursements }) => {
          this.report.set(report);
          this.budgetDisbursements.set(budget_disbursements ?? []);
          this.cashFlowAccount.set(cash_flow_account ?? null);
          this.canEditCashFlowAccount.set(can_edit_cash_flow_account === true);
        },
        error: () => this.loadFailed.set(true),
      });
  }
}
