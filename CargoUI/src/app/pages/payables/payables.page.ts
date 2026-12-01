import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Observable, Subject, catchError, map, of, startWith, switchMap } from 'rxjs';

import { OwnerPaymentRow, Payables, PayableLine, TruckPayablesCutoff } from '../../models/finance/payables.model';
import { BillingService } from '../../services/billing/billing.service';
import { expenseSpec } from '../../services/expense/expense.form';
import { ExpenseService } from '../../services/expense/expense.service';
import { FinanceService } from '../../services/finance/finance.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { PaymentDialog } from '../../shared/payment-dialog';
import { RecordDialog } from '../../shared/record-dialog';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { TableView } from '../../shared/table-view';
import { WalletPanel } from '../../shared/wallet-panel';
import { cutoffState } from '../owner-pay-report/owner-pay';
import { OwnerCutoffDialog, OwnerCutoffSelection } from './owner-cutoff-dialog';
import { PayrollSettleDialog } from './payroll-settle-dialog';
import { SubcontractorRatesDialog } from './subcontractor-rates-dialog';

@Component({
  selector: 'app-payables',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    Card,
    Icon,
    Modal,
    EmptyState,
    ErrorState,
    SkeletonRows,
    OwnerCutoffDialog,
    PayrollSettleDialog,
    SubcontractorRatesDialog,
    RouterLink,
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

  private readonly expenseForm = expenseSpec();

  protected readonly fmt = fmt;

  protected readonly payables = signal<Payables | null>(null);

  protected readonly walletFor = signal<PayableLine | null>(null);

  protected readonly opening = signal<string | null>(null);

  protected readonly failure = signal<string | null>(null);
  protected readonly cutoffDate = signal('');
  protected readonly cutoffBasis = signal<'owner' | 'payroll'>('owner');
  protected readonly ratesOpen = signal(false);
  private readonly refreshTruckPayables = new Subject<void>();
  protected readonly truckPayables = toSignal(
    toObservable(computed(() => ({ date: this.cutoffDate(), basis: this.cutoffBasis() }))).pipe(
      switchMap(({ date, basis }) => this.refreshTruckPayables.pipe(
        startWith(undefined),
        switchMap(() => this.finance.truckPayables(date || undefined, basis).pipe(
          map((report) => ({ report, failed: false })),
          catchError(() => of({ report: null, failed: true })),
          startWith({ report: null, failed: false }),
        )),
      )),
    ),
    { initialValue: { report: null as TruckPayablesCutoff | null, failed: false } },
  );

  constructor() {
    this.reload();

    this.payments.recorded.pipe(takeUntilDestroyed()).subscribe(() => this.reload());
    this.records
      .savedFor(this.expenseForm)
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.reload());
  }

  protected readonly groups = computed(() =>
    (this.payables()?.groups ?? []).filter((group) => group.count > 0),
  );

  protected readonly owesNothing = computed(
    () => this.payables() !== null && this.groups().length === 0,
  );

  protected readonly payrollFor = signal<PayableLine | null>(null);

  protected readonly ownerFor = signal<OwnerCutoffSelection | null>(null);
  protected readonly ownerState = cutoffState;

  protected openOwnerPayment(owner: OwnerPaymentRow, report: TruckPayablesCutoff): void {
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
        this.fetch(line, this.expenses.find(line.id), (expense) =>
          this.records.edit(this.expenseForm, expense),
        );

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

  protected ownerSettled(): void {
    this.ownerFor.set(null);
    this.reload();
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
