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
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize } from 'rxjs';
import { MoneyInput } from '../../shared/money-input';
import {
  ExpenseCategory,
  ScheduledExpense,
  ScheduledExpenseDetails,
} from '../../models/expense/expense.model';
import { ExpenseService } from '../../services/expense/expense.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';

@Component({
  selector: 'app-scheduled-expenses',
  imports: [MoneyInput, Card, Field, Modal, ReactiveFormsModule],
  templateUrl: './scheduled-expenses.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ScheduledExpenses {
  private readonly api = inject(ExpenseService);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private readonly fb = inject(FormBuilder).nonNullable;
  readonly categories = input<ExpenseCategory[] | null>(null);
  readonly changed = output<void>();

  protected readonly rows = signal<ScheduledExpense[] | null>(null);
  protected readonly busy = signal(false);
  protected readonly opened = signal(false);
  protected readonly editing = signal<ScheduledExpense | null>(null);
  protected readonly loadError = signal('');
  protected readonly error = signal('');
  protected readonly fmt = fmt;
  protected readonly canManage = computed(() => this.identity.can('expenses.manage'));
  protected readonly choices = computed(() =>
    (this.categories() ?? []).filter(
      (category) => category.status === 'active' || category.id === this.editing()?.category_id,
    ),
  );
  protected readonly frequency = { 1: 'Monthly', 3: 'Quarterly', 12: 'Yearly' } as const;
  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none';
  protected readonly form = this.fb.group({
    name: ['', [Validators.required, Validators.maxLength(120)]],
    payee: ['', Validators.maxLength(120)],
    category_id: ['', Validators.required],
    amount: this.fb.control<number | null>(null, [
      Validators.required,
      Validators.min(0.01),
      Validators.max(9999999999.99),
    ]),
    interval_months: this.fb.control<1 | 3 | 12>(1),
    next_due_on: ['', Validators.required],
    is_vatable: [false],
  });

  constructor() {
    this.load();
  }

  protected load(): void {
    this.loadError.set('');
    this.api
      .scheduled()
      .pipe(takeUntilDestroyed(this.destroy))
      .subscribe({
        next: (rows) => this.rows.set(rows),
        error: () => this.loadError.set('Could not load scheduled expenses.'),
      });
  }

  protected open(schedule: ScheduledExpense | null = null): void {
    this.editing.set(schedule);
    this.error.set('');
    this.form.reset({
      name: schedule?.name ?? '',
      payee: schedule?.payee ?? '',
      category_id: schedule?.category_id ?? '',
      amount: schedule ? schedule.amount_cents / 100 : null,
      interval_months: schedule?.interval_months ?? 1,
      next_due_on: schedule?.next_due_on ?? '',
      is_vatable: schedule?.is_vatable ?? false,
    });
    this.opened.set(true);
  }

  protected save(): void {
    if (this.busy()) return;
    const { amount, ...form } = this.form.getRawValue();
    if (this.form.invalid || amount === null || !form.name.trim()) {
      this.form.markAllAsTouched();
      this.error.set('Enter a bill name, category, amount, and due date.');
      return;
    }

    const details: ScheduledExpenseDetails = {
      ...form,
      name: form.name.trim(),
      payee: form.payee.trim() || null,
      amount_cents: Math.round(amount * 100),
    };
    const current = this.editing();
    this.persist(
      current
        ? this.api.updateScheduled(current.id, {
            ...details,
            next_due_on:
              details.next_due_on === current.next_due_on ? undefined : details.next_due_on,
          })
        : this.api.createScheduled(details),
    );
  }

  protected toggle(schedule: ScheduledExpense): void {
    if (!this.busy())
      this.persist(this.api.updateScheduled(schedule.id, { active: !schedule.active }));
  }

  private persist(request: ReturnType<ExpenseService['createScheduled']>): void {
    this.busy.set(true);
    this.error.set('');
    this.loadError.set('');
    request
      .pipe(
        takeUntilDestroyed(this.destroy),
        finalize(() => this.busy.set(false)),
      )
      .subscribe({
        next: () => {
          this.opened.set(false);
          this.load();
          this.changed.emit();
        },
        error: (response) => {
          const errors = Object.values(response.error?.errors ?? {}).flat();
          const message = String(errors[0] ?? 'Could not save the scheduled expense. Try again.');
          (this.opened() ? this.error : this.loadError).set(message);
        },
      });
  }
}
