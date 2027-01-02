import { DatePipe, NgTemplateOutlet, PercentPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, linkedSignal, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subject, catchError, map, of, startWith, switchMap } from 'rxjs';

import { treasuryLabels as accountLabels, TreasuryMovement } from '../../models/finance/cash-flow-source.model';
import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TreasuryChart, TreasuryMetric } from './treasury-chart';

const movementLabels: Record<string, string> = {
  balance_edit: 'Balance adjustment', budget_approval: 'Budget approved', transfer: 'Fund transfer',
  cash_advance_payout: 'Cash advance', loan_payout: 'Loan release', savings_refund: 'Return to savings',
  billing_receipt: 'Billing receipt', expense_payment: 'Expense payment', owner_payout: 'Owner payout',
  thirteenth_month_pay: '13th Month Pay',
  payroll_payment: 'Payroll payment', supplier_payment: 'Supplier payment',
};

@Component({
  selector: 'app-treasury-dashboard',
  host: { class: 'block' },
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, ErrorState, Icon, Modal, NgTemplateOutlet, PercentPipe, RouterLink, SkeletonRows, TreasuryChart],
  templateUrl: './treasury-dashboard.page.html',
  styleUrl: './treasury-dashboard.page.css',
})
export class TreasuryDashboardPage {
  private readonly finance = inject(FinanceService);
  private readonly identity = inject(IdentityService);
  private readonly preferenceKey = 'treasury-dashboard-' + this.identity.me()?.id;
  protected readonly editing = signal(false);
  protected readonly fundingFirst = signal(false);
  protected readonly firstName = computed(() => this.identity.name().trim().split(/\s+/)[0]);
  protected readonly labels = accountLabels;
  protected readonly fmt = fmt;
  protected readonly hideUnused = signal(false);
  protected readonly appearance = {
    coop: { icon: 'wallet', tile: 'bg-cr-warning-bg text-cr-warning', color: 'text-cr-warning' },
    checking: { icon: 'bank', tile: 'bg-cr-mint/10 text-cr-success', color: 'text-cr-mint' },
    cash_on_hand: { icon: 'banknote', tile: 'bg-cr-violet/10 text-cr-violet', color: 'text-cr-violet' },
    savings: { icon: 'coins', tile: 'bg-cr-sky/10 text-cr-sky', color: 'text-cr-sky' },
  };
  protected readonly refresh = new Subject<void>();
  protected readonly linkCode = signal('');
  protected readonly linking = signal(false);
  protected readonly linkError = signal(false);

  protected linkDiscord(): void {
    if (this.linking()) return;
    this.linking.set(true);
    this.linkError.set(false);
    this.finance.financeDiscordLink().subscribe({
      next: ({ code }) => { this.linkCode.set(code); this.linking.set(false); },
      error: () => { this.linkError.set(true); this.linking.set(false); },
    });
  }
  protected readonly dashboard = toSignal(this.refresh.pipe(
    startWith(undefined),
    switchMap(() => this.finance.treasuryDashboard().pipe(
      map(data => ({
        ...data,
        recent: data.recent ?? [],
        updated: fmt.time(new Date().toISOString()),
        showDistribution: data.total_cents > 0 && data.accounts.every(account => account.balance_cents >= 0),
      })),
      startWith(null),
      catchError(() => of(false as const)),
    )),
  ));

  protected readonly days = signal(30);
  protected readonly metric = signal<TreasuryMetric>('balance_cents');
  protected readonly period = computed(() => {
    const data = this.dashboard();
    return data ? data.periods?.find(p => p.days === this.days()) : undefined;
  });
  protected readonly series = computed(() => {
    const data = this.dashboard();
    return data ? data.history?.slice(-this.days()) ?? [] : [];
  });
  protected readonly flows = computed(() => {
    const p = this.period();
    if (!p) return [];
    return [
      { key: 'inflow_cents', title: 'Money In', amount: p.inflow_cents, previous: p.previous_inflow_cents, color: 'text-cr-violet' },
      { key: 'outflow_cents', title: 'Money Out', amount: p.outflow_cents, previous: p.previous_outflow_cents, color: 'text-cr-mint' },
    ] as const;
  });
  protected readonly accountIndex = linkedSignal({ source: this.dashboard, computation: (): number | null => null });
  protected readonly recentIndex = linkedSignal({ source: this.dashboard, computation: () => 0 });
  protected readonly recent = computed(() => {
    const data = this.dashboard();
    const start = this.recentIndex() * 3;
    return data ? data.recent?.slice(start, start + 3) ?? [] : [];
  });

  constructor() {
    try {
      const saved = JSON.parse(window.localStorage.getItem(this.preferenceKey) ?? 'null');
      if (!saved) return;
      if ([7, 30, 90].includes(saved.days)) this.days.set(saved.days);
      if (['balance_cents', 'inflow_cents', 'outflow_cents'].includes(saved.metric)) this.metric.set(saved.metric);
      this.hideUnused.set(saved.hideUnused === true);
      this.fundingFirst.set(saved.fundingFirst === true);
    } catch { /* Use defaults if storage is unavailable. */ }
  }

  protected saveView(days: number, metric: TreasuryMetric, fundingFirst: boolean, hideUnused: boolean): void {
    this.days.set(days);
    this.metric.set(metric);
    this.fundingFirst.set(fundingFirst);
    this.hideUnused.set(hideUnused);
    try {
      window.localStorage.setItem(this.preferenceKey, JSON.stringify({ days, metric, fundingFirst, hideUnused }));
    } catch { /* Changes still apply to the current view. */ }
    this.editing.set(false);
  }

  protected movementTitle(row: TreasuryMovement): string {
    return movementLabels[row.kind] ?? row.kind.replaceAll('_', ' ').replace(/^./, c => c.toUpperCase());
  }

  protected movementDetail(row: TreasuryMovement): string {
    const separator = row.net_cents === 0 && row.accounts.length === 2 ? ' → ' : ' · ';
    const accounts = row.accounts.map(key => accountLabels[key]).join(separator);
    return [accounts, row.category].filter(Boolean).join(' · ');
  }

  protected readonly accounts = computed(() => {
    const data = this.dashboard();
    if (!data) return [];
    if (!this.hideUnused()) return data.accounts;
    return data.accounts.map(account => ({
      ...account,
      categories: account.categories.filter(category => category.funded_cents || category.spent_cents),
    }));
  });
}
