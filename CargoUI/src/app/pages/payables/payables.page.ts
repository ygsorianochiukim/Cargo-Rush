import { NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, linkedSignal, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, Subject, catchError, map, of, startWith, switchMap } from 'rxjs';

import { OwnerPaymentRow, PayableGroup, Payables, PayableLine, TruckPayablesCutoff } from '../../models/finance/payables.model';
import { Expense } from '../../models/expense/expense.model';
import { BillingService } from '../../services/billing/billing.service';
import { expenseSpec } from '../../services/expense/expense.form';
import { ExpenseService } from '../../services/expense/expense.service';
import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { PaymentDialog } from '../../shared/payment-dialog';
import { RecordDialog } from '../../shared/record-dialog';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TableView } from '../../shared/table-view';
import { WalletPanel } from '../../shared/wallet-panel';
import { ScheduledExpenses } from '../expenses/scheduled-expenses';
import { cutoffState } from '../owner-pay-report/owner-pay';
import { OwnerCutoffDialog, OwnerCutoffSelection } from './owner-cutoff-dialog';
import { ExpenseSettleDialog } from './expense-settle-dialog';
import { PayrollSettleDialog } from './payroll-settle-dialog';
import { PayablesHistory } from './payables-history';
import { SubcontractorRatesDialog } from './subcontractor-rates-dialog';

const PAYABLE_TABS = [
  { key: 'rented', label: 'Rented trucks' },
  { key: 'subcontracted', label: 'Subcontracted trucks' },
  { key: 'wallets', label: 'Trucker wallets' },
  { key: 'expenses', label: 'Expenses' },
  { key: 'cards', label: 'Credit Cards' },
  { key: 'scheduled', label: 'Scheduled' },
  { key: 'payroll', label: 'Payroll' },
  { key: 'history', label: 'History' },
] as const;

@Component({
  selector: 'app-payables',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    Card,
    Icon,
    Modal,
    NgTemplateOutlet,
    ErrorState,
    SkeletonRows,
    OwnerCutoffDialog,
    ExpenseSettleDialog,
    PayrollSettleDialog,
    PayablesHistory,
    SubcontractorRatesDialog,
    RouterLink,
    ScheduledExpenses,
    TableView,
    WalletPanel,
  ],
  templateUrl: './payables.page.html',
})
export class PayablesPage {
  private readonly finance = inject(FinanceService);
  private readonly billing = inject(BillingService);
  private readonly expenses = inject(ExpenseService);
  private readonly payments = inject(PaymentDialog);
  private readonly records = inject(RecordDialog);
  private readonly identity = inject(IdentityService);

  private readonly expenseForm = expenseSpec();

  protected readonly fmt = fmt;

  protected readonly payables = signal<Payables | null>(null);

  protected readonly walletFor = signal<PayableLine | null>(null);
  protected readonly expenseFor = signal<Expense | null>(null);

  protected readonly opening = signal<string | null>(null);

  protected readonly failure = signal<string | null>(null);
  protected readonly tabs = PAYABLE_TABS;
  protected readonly tab = signal<(typeof PAYABLE_TABS)[number]['key']>('rented');
  protected readonly canViewSchedules = computed(() => this.identity.can('expenses.view'));
  private readonly retryCategories = new Subject<void>();
  protected readonly scheduleCategories = toSignal(
    toObservable(computed(() => this.tab() === 'scheduled' && this.canViewSchedules())).pipe(
      switchMap((visible) => visible
        ? this.retryCategories.pipe(
          startWith(undefined),
          switchMap(() => this.expenses.categories().pipe(
            catchError(() => of(false as const)),
            startWith(null),
          )),
        )
        : of(null)),
    ),
    { initialValue: null },
  );
  protected readonly cutoffDate = signal('');
  protected readonly cutoffBasis = signal<'owner' | 'payroll'>('owner');
  protected readonly activeBasis = computed(() => this.tab() === 'subcontracted' ? 'subcontracted' as const : this.cutoffBasis());
  private readonly cutoffQuery = computed(() => ({ date: this.cutoffDate(), basis: this.activeBasis() }));
  protected readonly ratesOpen = signal(false);
  private readonly refreshTruckPayables = new Subject<void>();
  private readonly cutoffResult = toSignal(
    toObservable(this.cutoffQuery).pipe(
      switchMap((query) => this.refreshTruckPayables.pipe(
        startWith(undefined),
        switchMap(() => this.finance.truckPayables(query.date || undefined, query.basis).pipe(
          map((report) => ({ query, report, failed: false })),
          catchError(() => of({ query, report: null, failed: true })),
          startWith({ query, report: null, failed: false }),
        )),
      )),
    ),
  );
  protected readonly truckPayables = computed(() => {
    const result = this.cutoffResult();
    // Hide the previous payment actions immediately, even before the new request starts.
    return result?.query === this.cutoffQuery() ? result : { report: null, failed: false };
  });
  protected readonly selectedDate = computed(() => {
    const report = this.truckPayables().report;
    const date = this.cutoffDate();
    return report?.minimum && date && date < report.minimum ? report.minimum : date || report?.end || '';
  });

  protected selectDate(input: HTMLInputElement): void {
    if (input.validity.rangeUnderflow) input.value = input.min;
    this.cutoffDate.set(input.value);
  }

  protected retryScheduleCategories(): void {
    this.retryCategories.next();
  }

  constructor() {
    const query = inject(ActivatedRoute).snapshot.queryParamMap;
    const requested = PAYABLE_TABS.find(item => item.key === query.get('tab'));
    if (requested) this.tab.set(requested.key);
    const cutoff = query.get('cutoff');
    if (requested?.key === 'subcontracted' && cutoff && /^\d{4}-\d{2}-\d{2}$/.test(cutoff)) this.cutoffDate.set(cutoff);
    this.reload();

    this.payments.recorded.pipe(takeUntilDestroyed()).subscribe(() => this.reload());
    this.records.savedFor(this.expenseForm).pipe(takeUntilDestroyed()).subscribe(() => this.reload());
  }

  protected readonly groups = computed(() => {
    const tab = this.tab();

    const groups = this.payables()?.groups ?? [];
    if (tab === 'cards') {
      const byCard = new Map<string, PayableLine[]>();
      for (const line of groups.flatMap(group => group.lines)) {
        if (!line.is_credit_card_charge) continue;
        const id = line.credit_card_id ?? 'unassigned';
        if (!byCard.has(id)) byCard.set(id, []);
        byCard.get(id)!.push({ ...line, detail: line.detail.replace(/^Credit card charge \u00b7 /, '') });
      }
      return Array.from(byCard, ([key, lines]) => ({
        key, lines, label: lines[0].credit_card_label ?? 'Card Not Recorded', icon: 'wallet',
        total_cents: lines.reduce((sum, line) => sum + line.amount_cents, 0),
        overdue_count: lines.filter(line => line.overdue).length,
      }));
    }
    return groups.flatMap((group) => {
      const lines = this.tabLines(group, tab).filter(line => !line.is_credit_card_charge);
      return lines.length ? [{
        ...group,
        label: group.key === 'truck_owners' ? 'Owner cutoff balances'
          : group.key === 'other' ? (tab === 'scheduled' ? 'Bills due' : 'Other expenses') : group.label,
        lines,
        total_cents: lines.reduce((total, line) => total + line.amount_cents, 0),
        overdue_count: lines.filter((line) => line.overdue).length,
      }] : [];
    });
  });

  protected readonly cutoffTrucks = computed(() =>
    (this.truckPayables().report?.trucks ?? []).filter(({ arrangement }) => {
      if (this.tab() === 'rented') return arrangement === 'rented' || arrangement === 'rented_share';
      if (this.tab() === 'subcontracted') return arrangement === 'subcontracted';
      return arrangement === 'owned' || !arrangement;
    }),
  );
  protected readonly cutoffTotal = computed(() =>
    this.cutoffTrucks().reduce((total, truck) => total + truck.total_cents, 0),
  );
  protected readonly truckExtras = computed(() =>
    this.cutoffTrucks().reduce((total, truck) => total + truck.expense_cents + truck.supplier_cents, 0),
  );
  protected readonly showTrucks = linkedSignal({
    source: () => this.truckPayables().report?.start,
    computation: () => false,
  });
  protected readonly ownerPayments = computed(() =>
    (this.truckPayables().report?.owner_payments ?? []).filter((owner) =>
      this.tab() === 'rented' ? owner.truck_scope === 'rented_share'
        : owner.truck_scope === 'subcontracted' || owner.truck_scope === 'mixed',
    ),
  );
  protected readonly ownerTotals = computed(() => {
    let unpaid = 0;
    let inTransit = 0;
    for (const owner of this.ownerPayments()) {
      if (owner.state === 'unpaid') unpaid += Math.max(0, owner.net_cents);
      if (owner.state === 'processing') inTransit += owner.settlement?.amount_cents ?? 0;
    }
    return { unpaid, inTransit };
  });

  // The overview spans all dates. Payment amounts and actions always come from the cutoff report.
  private readonly subcontractorLines = computed(() =>
    this.payables()?.groups.find(group => group.key === 'truck_owners')?.lines
      .filter(line => line.truck_scope === 'subcontracted' || line.truck_scope === 'mixed') ?? [],
  );
  protected readonly overdueOwners = computed(() => {
    const report = this.truckPayables().report;
    return new Set(this.subcontractorLines()
      .filter(line => report && line.overdue && line.period_start === report.start && line.period_end === report.end)
      .map(line => line.trucker_id));
  });
  protected readonly outstandingCutoffs = computed(() => {
    const periods = new Map<string, string>();
    const report = this.truckPayables().report;
    if (!report?.minimum) return [];
    for (const line of this.subcontractorLines()) {
      if (line.period_end === report.end) continue;
      if (line.period_start && line.period_start >= report.minimum && line.period_end && line.period_label) {
        periods.set(line.period_end, line.period_label);
      }
    }
    return Array.from(periods, ([end, label]) => ({ end, label })).sort((a, b) => b.end.localeCompare(a.end));
  });

  private tabLines(group: PayableGroup, tab: (typeof PAYABLE_TABS)[number]['key']): PayableLine[] {
    switch (group.key) {
      case 'truck_owners':
        if (tab === 'rented') return group.lines.filter((line) => line.truck_scope === 'rented_share');
        return [];
      case 'rented_trucks':
        return tab === 'rented' ? group.lines : [];
      case 'truckers':
        return tab === 'wallets' ? group.lines : [];
      case 'supplier_bills':
        return tab === 'expenses' ? group.lines : [];
      case 'payroll':
        return tab === 'payroll' ? group.lines : [];
      case 'other':
        if (tab === 'scheduled') return group.lines.filter((line) => line.scheduled);
        if (tab === 'expenses') return group.lines.filter((line) => !line.scheduled);
        return [];
    }
  }

  protected readonly payrollFor = signal<PayableLine | null>(null);

  protected readonly ownerFor = signal<OwnerCutoffSelection | null>(null);
  protected ownerState(owner: OwnerPaymentRow) {
    if (this.tab() !== 'subcontracted') return cutoffState(owner);
    if (owner.state === 'processing') return { label: 'In transit', tone: 'bg-cr-blue/10 text-cr-blue' };
    if (owner.state === 'unpaid' && owner.net_cents > 0 && this.overdueOwners().has(owner.id)) {
      return { label: 'Overdue', tone: 'bg-cr-red-bg text-cr-red' };
    }
    return cutoffState(owner);
  }

  protected openOwnerPayment(owner: OwnerPaymentRow, report: TruckPayablesCutoff): void {
    if (this.activeBasis() === 'payroll' || this.truckPayables().report !== report) return;
    this.ownerFor.set({
      name: owner.name,
      trucker_id: owner.id,
      period_start: report.start,
      period_end: report.end,
      period_label: report.label,
    });
  }

  protected settle(line: PayableLine): void {
    this.failure.set(null);

    switch (line.settle_at) {
      case '/truckers':
        this.walletFor.set(line);

        return;

      case '/payables/owners':
        this.ownerFor.set(line);

        return;

      case '/payroll':
      case '/payroll/crew':
        this.payrollFor.set(line);

        return;

      case '/billing':
        this.fetch(line, this.billing.find(line.id), (invoice) => {
          if (invoice.balance_cents > 0) this.payments.forInvoice(invoice);
          else this.reload();
        });

        return;

      case '/expenses':
        this.fetch(line, this.expenses.find(line.id), (expense) => {
          if (expense.status !== 'pending') this.reload();
          else if (expense.currency === 'PHP') this.expenseFor.set(expense);
          else this.records.edit(this.expenseForm, expense);
        });

        return;
    }
  }

  protected closeWallet(): void {
    this.walletFor.set(null);
  }

  protected payrollSettled(): void {
    this.payrollFor.set(null);
    this.reload();
  }

  protected expenseSettled(payment: string | null): void {
    this.expenseFor.set(null);
    this.reload();
    if (payment) this.downloadSettlement(payment);
  }

  protected ownerSettled(payment: string | null): void {
    this.ownerFor.set(null);
    this.reload();
    if (payment && this.tab() === 'rented') this.downloadSettlement(payment);
  }

  private downloadSettlement(payment: string): void {
    this.finance.downloadSettlement(payment).subscribe({
      error: () => this.failure.set('Payment recorded. Download the SOA from History.'),
    });
  }

  protected reload(): void {
    this.refreshTruckPayables.next();
    this.finance.payables().subscribe({
      next: (payables) => this.payables.set(payables),
      error: () => this.failure.set('Could not load what is owed. Check the connection.'),
    });
  }

  private fetch<T>(line: PayableLine, source: Observable<T>, then: (record: T) => void): void {
    this.opening.set(line.id);

    source.subscribe({
      next: (record) => {
        this.opening.set(null);
        then(record);
      },
      error: (error: HttpErrorResponse) => {
        this.opening.set(null);
        this.failure.set(
          error.status === 403
            ? 'You can see this debt but not settle it. Ask someone who manages it.'
            : error.status === 404
              ? 'That record is gone. The list has been refreshed.'
              : 'Could not open that. Check the connection and try again.',
        );

        if (error.status === 404) this.reload();
      },
    });
  }

  protected money = fmt.pesos;
  protected date = fmt.date;
}
