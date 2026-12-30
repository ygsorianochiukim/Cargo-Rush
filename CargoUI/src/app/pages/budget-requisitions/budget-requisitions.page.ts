import { PayrollRequestDialog } from '../../shared/payroll-request-dialog';
import { BudgetCategoryEditor, BudgetSubcategoryField } from '../../shared/budget-categories';
import { DatePipe, NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute } from '@angular/router';
import { catchError, exhaustMap, finalize, of, startWith, switchMap, timer } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { BudgetDecision, BudgetFundingSource, BudgetRequisition, FundTransferDestination } from '../../models/finance/budget-requisition.model';
import { ApiError } from '../../models/shared/envelope.model';
import { FinanceService } from '../../services/finance/finance.service';
import type { PayrollFundRequest } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';

@Component({
  selector: 'app-budget-requisitions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [BudgetCategoryEditor, BudgetSubcategoryField, PayrollRequestDialog, MoneyInput, Card, DatePipe, EmptyState, ErrorState, Field, Icon, Modal, NgTemplateOutlet, ReactiveFormsModule, SkeletonRows, TablePager],
  templateUrl: './budget-requisitions.page.html',
})
export class BudgetRequisitionsPage {
  private readonly finance = inject(FinanceService);
  private readonly identity = inject(IdentityService);
  protected readonly selectedRequest = signal<PayrollFundRequest | null>(null);
  private readonly destroy = inject(DestroyRef);
  private readonly fb = inject(FormBuilder);

  protected readonly fmt = fmt;
  protected readonly view = inject(ActivatedRoute).snapshot.data['view'] === 'approvals' ? 'approvals' : 'requests';
  protected readonly canAccess = computed(() => this.view === 'approvals'
    ? (this.identity.me()?.permissions.includes('finance.budget.approve') ?? false)
    : this.identity.can('finance.view'),
  );
  protected readonly canRequestTransfer = computed(() =>
    this.identity.can('expenses.manage') || this.identity.can('finance.manage'),
  );
  protected readonly query = signal({
    page: 1,
    per_page: 10,
    status: this.view === 'approvals' ? 'pending' : 'all',
  });

  protected readonly statuses = {
    pending: { label: 'Pending', className: 'bg-cr-warning-bg text-cr-warning' },
    approved: { label: 'Approved', className: 'bg-cr-success-bg text-cr-success' },
    declined: { label: 'Rejected', className: 'bg-cr-red-bg text-cr-red' },
  };

  private readonly listQuery = computed(() => {
    if (!this.canAccess()) return null;

    const { status, ...query } = this.query();
    return { ...query, status: status === 'all' ? undefined : status };
  });
  protected readonly page = toSignal(toObservable(this.listQuery).pipe(
    switchMap((params) => params === null ? of(null) :
      timer(0, 15_000).pipe(
        exhaustMap(() => this.finance.budgetRequisitions(this.view, params).pipe(catchError(() => of(false as const)))),
        startWith(null),
      )),
  ), { initialValue: null });
  protected readonly payrollQueue = computed(() => {
    const page = this.page();
    return page ? (page.meta?.['pending_payroll_requests'] as PayrollFundRequest[] | undefined) ?? [] : [];
  });
  protected readonly total = computed(() => {
    const page = this.page();
    return page ? Number(page.meta?.['total'] ?? 0) : 0;
  });

  protected readonly form = this.fb.nonNullable.group({
    title: ['', [Validators.required, Validators.maxLength(120)]],
    purpose: ['', [Validators.required, Validators.maxLength(2000)]],
    amount: this.fb.control<number | null>(null, [
      Validators.required, Validators.min(0.01), Validators.max(999999999.99),
      Validators.pattern(/^\d+(\.\d{1,2})?$/),
    ]),
    neededOn: [''],
    transferDestination: this.fb.nonNullable.control<FundTransferDestination | ''>(''),
  });
  protected readonly decisionForm = this.fb.nonNullable.group({
    note: ['', Validators.maxLength(1000)],
  });
  protected readonly formOpen = signal(false);
  protected readonly editingCategories = signal(false);
  protected readonly subcategory = signal('');
  protected readonly reapplication = signal<BudgetRequisition | null>(null);
  protected readonly transferRequest = signal(false);
  protected readonly requestTitle = computed(() => {
    if (this.transferRequest()) return this.reapplication() ? 'Revise fund transfer request' : 'Request fund transfer';
    return this.reapplication() ? 'Revise budget request' : 'Request budget';
  });
  protected readonly transferDestinations: Record<FundTransferDestination, string> = {
    checking: 'Checking', cash_on_hand: 'Cash on hand',
  };
  protected readonly payment = signal<BudgetRequisition | null>(null);
  protected readonly fundingSources: Record<BudgetFundingSource, string> = {
    cash_on_hand: 'Cash on hand', savings: 'Savings', linked_bank: 'Linked bank account',
    shareholder_funds: 'Additional shareholder funds', net_income: 'Net income',
  };
  protected readonly paymentForm = this.fb.nonNullable.group({
    reference: ['', [Validators.required, Validators.maxLength(120)]],
  });
  protected readonly decision = signal<{ request: BudgetRequisition; status: BudgetDecision } | null>(null);
  protected readonly busy = signal(false);
  protected readonly formError = signal<string | null>(null);
  protected readonly feedback = signal<{ message: string; error?: boolean } | null>(null);
  protected readonly discordCode = signal<string | null>(null);

  protected reviewPayroll(id: string, status: BudgetDecision): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.finance.decidePayrollRequest(id, status).pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
      next: () => {
        this.selectedRequest.set(null);
        this.feedback.set({ message: 'Payroll request ' + status + '.' });
        this.reload();
      },
      error: (error: HttpErrorResponse) => this.feedback.set({ message: this.message(error, 'Could not save the decision.'), error: true }),
    });
  }

  protected linkDiscord(): void {
    if (this.view !== 'approvals' || !this.canAccess() || this.busy()) return;

    this.busy.set(true);
    this.discordCode.set(null);
    this.feedback.set(null);
    this.finance.budgetDiscordLink().pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.busy.set(false)),
    ).subscribe({
      next: ({ code }) => this.discordCode.set(code),
      error: (error: HttpErrorResponse) => {
        this.feedback.set({ message: this.message(error, 'Could not create a Discord link code.'), error: true });
      },
    });
  }

  protected filter(status: string): void {
    this.query.update((query) => ({ ...query, status, page: 1 }));
  }

  protected pageTo(index: number): void {
    this.query.update((query) => ({ ...query, page: index + 1 }));
  }

  protected setPageSize(perPage: number): void {
    this.query.update((query) => ({ ...query, page: 1, per_page: perPage }));
  }

  protected reload(): void {
    this.pageTo(0);
  }

  protected openRequest(request: BudgetRequisition | null = null, transfer = false): void {
    this.reapplication.set(request);
    this.subcategory.set('');
    this.transferRequest.set(transfer || !!request?.transfer_destination);
    this.form.reset(request ? {
      title: request.title, purpose: request.purpose, amount: request.amount_cents / 100, neededOn: request.needed_on ?? '',
      transferDestination: request.transfer_destination ?? '',
    } : undefined);
    this.formError.set(null);
    this.formOpen.set(true);
  }

  protected submitRequest(): void {
    if (this.view !== 'requests' || !this.canAccess() || this.busy() || this.form.invalid || !this.subcategory()) return;

    const { title, purpose, amount, neededOn, transferDestination } = this.form.getRawValue();
    const transfer = this.transferRequest();
    const original = this.reapplication();
    if (transfer && (!this.canRequestTransfer() || !transferDestination)) return;
    if (!title.trim() || !purpose.trim() || amount === null) {
      this.formError.set('Enter a title, a purpose, and an amount for the request.');
      return;
    }

    this.busy.set(true);
    this.formError.set(null);
    const payload = {
      title: title.trim(),
      purpose: purpose.trim(),
      amount_cents: Math.round(amount * 100),
      needed_on: neededOn || null,
      budget_subcategory: this.subcategory(),
      ...(transfer && !original ? { transfer_destination: transferDestination || null } : {}),
    };
    const submission = original ? this.finance.reapplyBudget(original.id, payload) : this.finance.requestBudget(payload);
    submission.pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
      next: () => {
        this.formOpen.set(false);
        this.filter('all');
        this.feedback.set({ message: `${transfer ? 'Fund transfer' : 'Budget'} request submitted for approval.` });
      },
      error: (error: HttpErrorResponse) => this.formError.set(this.message(error, 'Could not submit the request.')),
    });
  }

  protected openPayment(request: BudgetRequisition): void {
    this.paymentForm.reset();
    this.formError.set(null);
    this.payment.set(request);
  }

  protected submitPayment(): void {
    const request = this.payment();
    if (!request || this.busy()) return;
    const reference = this.paymentForm.controls.reference.value.trim();
    if (request.received_at && (!reference || this.paymentForm.invalid)) return;
    this.busy.set(true);
    this.formError.set(null);
    this.finance.recordBudgetReceipt(request.id, request.received_at ? reference : null)
      .pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
        next: () => {
          this.payment.set(null);
          this.feedback.set({ message: request.received_at ? 'Receipt reference saved.' : 'Money received. You can now add the reference.' });
          this.reload();
        },
        error: (error: HttpErrorResponse) => this.formError.set(this.message(error, 'Could not save the receipt.')),
      });
  }

  protected openDecision(request: BudgetRequisition, status: BudgetDecision): void {
    this.decisionForm.reset();
    this.formError.set(null);
    this.decision.set({ request, status });
  }

  protected linkEmployee(): void {
    if (this.busy()) return;

    this.busy.set(true);
    this.feedback.set(null);
    this.identity.linkOwnAdministratorLogin().pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.busy.set(false)),
    ).subscribe({
      next: () => {
        this.feedback.set({ message: 'Employee record linked.' });
        this.reload();
      },
      error: (error: HttpErrorResponse) => {
        this.feedback.set({ message: this.message(error, 'Could not link your employee record.'), error: true });
      },
    });
  }

  protected submitDecision(): void {
    const decision = this.decision();
    if (!decision || this.view !== 'approvals' || !this.canAccess() || this.busy() || this.decisionForm.invalid) return;

    this.busy.set(true);
    this.formError.set(null);
    const note = this.decisionForm.controls.note.value.trim() || null;
    this.finance.decideBudget(decision.request.id, decision.status, note)
      .pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
        next: ({ status }) => {
          this.decision.set(null);
          const transfer = !!decision.request.transfer_destination;
          this.feedback.set({ message: status === 'approved' && transfer
            ? 'Fund transfer approved and recorded in Cash Flow.'
            : `${transfer ? 'Fund transfer' : 'Budget'} request ${status}.` });
          this.reload();
        },
        error: (error: HttpErrorResponse) => {
          const message = this.message(error, 'Could not save the budget decision.');
          if (error.status === 409) {
            this.decision.set(null);
            this.feedback.set({ message, error: true });
            this.reload();
          } else {
            this.formError.set(message);
          }
        },
      });
  }

  private message(error: HttpErrorResponse, fallback: string): string {
    return (error.error as ApiError | null)?.message || fallback;
  }
}
