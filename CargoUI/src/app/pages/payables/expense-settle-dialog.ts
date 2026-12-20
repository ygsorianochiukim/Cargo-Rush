import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, input, linkedSignal, output, signal } from '@angular/core';
import { finalize } from 'rxjs';

import { Expense } from '../../models/expense/expense.model';
import { CashFlowSource } from '../../models/finance/cash-flow-source.model';
import { ExpenseService } from '../../services/expense/expense.service';
import { CashFlowSourceField } from '../../shared/cash-flow-source-field';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';

@Component({
  selector: 'app-expense-settle-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CashFlowSourceField, Modal],
  template: `
    <app-modal [open]="true" [title]="expense().is_credit_card_charge ? 'Pay credit card charge' : 'Settle expense'" [subtitle]="expense().payee ?? expense().category_name ?? undefined"
      icon="wallet" size="sm" [locked]="busy()" (closed)="closed.emit()">
      <p class="mb-4 text-lg font-semibold">{{ fmt.pesos(expense().amount_cents) }}</p>
      <app-cash-flow-source-field [(source)]="source" [disabled]="busy()" />
      @if (expense().category_key === 'truck-rental') {
        <p class="mt-3 text-xs text-cr-ink-muted">Downloads the SOA.</p>
      }
      @if (error(); as message) {
        <p class="mt-3 text-sm text-cr-red" role="alert">{{ message }}</p>
      }
      <ng-container modal-footer>
        <button type="button" class="rounded-control px-3 py-2 text-sm font-semibold"
          [disabled]="busy()" (click)="closed.emit()">Cancel</button>
        <button type="button" class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50"
          [disabled]="busy() || !source()" (click)="confirm()">{{ busy() ? 'Recording…' : 'Settle expense' }}</button>
      </ng-container>
    </app-modal>
  `,
})
export class ExpenseSettleDialog {
  private readonly expenses = inject(ExpenseService);
  readonly expense = input.required<Expense>();
  readonly settled = output<string | null>();
  readonly closed = output<void>();

  protected readonly fmt = fmt;
  protected readonly source = linkedSignal<CashFlowSource | ''>(() => this.expense().cash_flow_payment_source ?? '');
  protected readonly busy = signal(false);
  protected readonly error = signal<string | null>(null);

  protected confirm(): void {
    const source = this.source();
    if (!source || this.busy()) return;

    this.busy.set(true);
    this.error.set(null);
    this.expenses.settle(this.expense().id, source).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: paid => this.settled.emit(this.expense().category_key === 'truck-rental' ? paid.cash_flow_payment_id ?? null : null),
      error: (error: HttpErrorResponse) => this.error.set(error.error?.message ?? 'Could not settle this expense.'),
    });
  }
}
