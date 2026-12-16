import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute } from '@angular/router';
import { catchError, finalize, of, startWith, switchMap } from 'rxjs';

import { BudgetDecision, BudgetRequisition } from '../../models/finance/budget-requisition.model';
import { ApiError } from '../../models/shared/envelope.model';
import { FinanceService } from '../../services/finance/finance.service';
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
  imports: [Card, DatePipe, EmptyState, ErrorState, Field, Icon, Modal, ReactiveFormsModule, SkeletonRows, TablePager],
  templateUrl: './budget-requisitions.page.html',
})
export class BudgetRequisitionsPage {
  private readonly finance = inject(FinanceService);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private readonly fb = inject(FormBuilder);

  protected readonly fmt = fmt;
  protected readonly view = inject(ActivatedRoute).snapshot.data['view'] === 'approvals' ? 'approvals' : 'requests';
  protected readonly canAccess = computed(() => this.view === 'approvals'
    ? (this.identity.me()?.permissions.includes('finance.budget.approve') ?? false)
    : this.identity.can('finance.view'),
  );
  protected readonly query = signal({
    page: 1,
    per_page: 10,
    status: this.view === 'approvals' ? 'pending' : 'all',
  });

  protected readonly statuses = {
    pending: { label: 'Pending', className: 'bg-cr-warning-bg text-cr-warning' },
    approved: { label: 'Approved', className: 'bg-cr-success-bg text-cr-success' },
    declined: { label: 'Declined', className: 'bg-cr-red-bg text-cr-red' },
  };

  private readonly listQuery = computed(() => {
    if (!this.canAccess()) return null;

    const { status, ...query } = this.query();
    return { ...query, status: status === 'all' ? undefined : status };
  });
  protected readonly page = toSignal(toObservable(this.listQuery).pipe(
    switchMap((params) => params === null ? of(null) :
      this.finance.budgetRequisitions(this.view, params).pipe(
        startWith(null),
        catchError(() => of(false as const)),
      )),
  ), { initialValue: null });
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
  });
  protected readonly decisionNote = this.fb.nonNullable.control('', Validators.maxLength(1000));
  protected readonly formOpen = signal(false);
  protected readonly decision = signal<{ request: BudgetRequisition; status: BudgetDecision } | null>(null);
  protected readonly busy = signal(false);
  protected readonly formError = signal<string | null>(null);
  protected readonly feedback = signal<{ message: string; error?: boolean } | null>(null);
  protected readonly discordCode = signal<string | null>(null);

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

  protected openRequest(): void {
    this.form.reset();
    this.formError.set(null);
    this.formOpen.set(true);
  }

  protected submitRequest(): void {
    if (this.view !== 'requests' || !this.canAccess() || this.busy() || this.form.invalid) return;

    const { title, purpose, amount, neededOn } = this.form.getRawValue();
    if (!title.trim() || !purpose.trim() || amount === null) {
      this.formError.set('Enter a title, a purpose, and an amount for the request.');
      return;
    }

    this.busy.set(true);
    this.formError.set(null);
    this.finance.requestBudget({
      title: title.trim(),
      purpose: purpose.trim(),
      amount_cents: Math.round(amount * 100),
      needed_on: neededOn || null,
    }).pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
      next: () => {
        this.formOpen.set(false);
        this.filter('all');
        this.feedback.set({ message: 'Budget request submitted for approval.' });
      },
      error: (error: HttpErrorResponse) => this.formError.set(this.message(error, 'Could not submit the budget request.')),
    });
  }

  protected openDecision(request: BudgetRequisition, status: BudgetDecision): void {
    this.decisionNote.reset();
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
    if (!decision || this.view !== 'approvals' || !this.canAccess() || this.busy() || this.decisionNote.invalid) return;

    this.busy.set(true);
    this.formError.set(null);
    this.finance.decideBudget(decision.request.id, decision.status, this.decisionNote.value.trim() || null)
      .pipe(takeUntilDestroyed(this.destroy), finalize(() => this.busy.set(false))).subscribe({
        next: ({ status }) => {
          this.decision.set(null);
          this.feedback.set({ message: status === 'approved' ? 'Budget request approved.' : 'Budget request declined.' });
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
