import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, output } from '@angular/core';

import { DeductionPlan, PayRunLine } from '../../models/hr/payroll.model';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';
import { MoneyInput } from '../../shared/money-input';

interface Row {
  id: string;
  label: string;
  due: string;
  balance: number;
  interest: number;
  amount: string;
}

@Component({
  selector: 'app-payroll-deductions',
  imports: [Modal, MoneyInput],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-modal [open]="true" [locked]="busy()" title="Review deductions"
      [subtitle]="line().name + ' · ' + period()" icon="wallet" (closed)="closed.emit()">
      <div class="space-y-4 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <p class="font-semibold">Available for deduction · {{ fmt.pesos(due()) }}</p>
            <p class="text-xs text-cr-ink-muted">50% limit · {{ fmt.pesos(limit()) }}</p>
          </div>
          <button type="button" [class]="button" [disabled]="busy() || due() > limit() || !due()"
            (click)="all()">Deduct all</button>
        </div>
        @if (due() > limit()) {
          <p data-warning="Deduction limit" class="rounded-control bg-cr-warning-bg p-3">The balance exceeds the limit. Choose partial amounts or skip a deduction.</p>
        }
        @for (row of rows(); track row.id; let i = $index) {
          <div class="border-t border-cr-line pt-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <label [for]="'pay-debt-' + i">
                <span class="font-semibold">{{ row.label }}</span>
                @if (row.due) { <span class="text-xs text-cr-ink-muted"> · {{ fmt.date(row.due) }}</span> }
                <span class="block text-xs text-cr-ink-muted">
                  Due {{ fmt.pesos(row.balance) }}
                  @if (row.interest) { including {{ fmt.pesos(row.interest) }} interest }
                </span>
              </label>
              <div class="flex flex-wrap items-center gap-2">
                <input #amount type="text" moneyInput min="0" [id]="'pay-debt-' + i" [disabled]="busy()"
                  class="cr-num w-28 rounded-control border border-cr-line bg-cr-surface px-2 py-1.5 text-right"
                  [moneyValue]="row.amount" (moneyEdit)="set(i, $event)" [attr.aria-invalid]="invalid(row)" />
                <button type="button" [class]="button" [disabled]="busy()" (click)="set(i, pesos(row.balance))">All</button>
                <button type="button" [class]="button" [disabled]="busy()" (click)="amount.focus(); amount.select()">Deduct part</button>
                <button type="button" [class]="button" [disabled]="busy()" (click)="set(i, '0')">Skip</button>
              </div>
            </div>
            @if (invalid(row)) {
              <p class="mt-1 text-xs text-cr-red">Enter ₱0 to {{ fmt.pesos(row.balance) }} with up to two decimal places.</p>
            } @else {
              <p class="mt-1 text-xs text-cr-ink-muted">
                @if (row.interest) {
                  Interest {{ fmt.pesos(interest(row)) }} · Principal {{ fmt.pesos(cents(row) - interest(row)) }} ·
                }
                Remaining {{ fmt.pesos(row.balance - cents(row)) }}
              </p>
            }
          </div>
        }
        <div class="space-y-1 rounded-control bg-cr-tint p-3" aria-live="polite">
          <div class="flex justify-between"><span>Deduct this cutoff</span><strong>{{ fmt.pesos(total()) }}</strong></div>
          @if (total() > limit()) {
            <p class="text-cr-red">Reduce deductions by {{ fmt.pesos(total() - limit()) }}.</p>
          } @else if (valid()) {
            <div class="flex justify-between"><span>Carry forward</span><span>{{ fmt.pesos(due() - total()) }}</span></div>
            <div class="flex justify-between font-semibold"><span>Take-home pay</span><span>{{ fmt.pesos(net()) }}</span></div>
          }
        </div>
        <p class="text-xs text-cr-ink-muted">Each installment pays interest first. Saving leaves unpaid amounts outstanding without creating a new loan. Future installments stay scheduled.</p>
        @if (error()) { <p role="alert" class="text-cr-red">{{ error() }}</p> }
      </div>
      <div modal-footer class="flex flex-wrap gap-2">
        @if (line().deduction_options?.manual) {
          <button type="button" [class]="button" [disabled]="busy()" (click)="save.emit(null)">Restore automatic</button>
        }
        <button type="button" [class]="button" [disabled]="busy()" (click)="closed.emit()">Cancel</button>
        <button type="button" class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50"
          [disabled]="busy() || !valid()" (click)="submit()">Save deductions</button>
      </div>
    </app-modal>
  `,
})
export class PayrollDeductions {
  readonly line = input.required<PayRunLine>();
  readonly period = input.required<string>();
  readonly busy = input(false);
  readonly error = input<string | null>(null);
  readonly closed = output<void>();
  readonly save = output<DeductionPlan | null>();
  protected readonly fmt = fmt;
  protected readonly button = 'rounded-control border border-cr-line px-2 py-1.5 text-xs font-semibold hover:bg-cr-tint disabled:opacity-50';

  protected readonly rows = linkedSignal<Row[]>(() => {
    const line = this.line();
    const options = line.deduction_options!;
    const rows: Row[] = options.items.map(item => ({
      id: item.id, label: item.kind === 'cash_advance' ? 'Cash advance (CA)' : item.label,
      due: item.due, balance: item.balance_cents, interest: item.interest_cents, amount: this.pesos(item.selected_cents),
    }));
    if (options.mart_cents || line.store_deduction_cents) {
      rows.unshift({ id: 'mart', label: 'Mart Utang', due: '', balance: options.mart_cents,
        interest: 0, amount: this.pesos(line.store_deduction_cents) });
    }
    return rows;
  });
  protected readonly limit = computed(() => this.line().deduction_options!.limit_cents);
  protected readonly due = computed(() => this.rows().reduce((sum, row) => sum + row.balance, 0));
  protected readonly total = computed(() => this.rows().reduce((sum, row) => sum + this.cents(row), 0));
  protected readonly valid = computed(() => this.total() <= this.limit() && !this.rows().some(row => this.invalid(row)));
  protected readonly net = computed(() => {
    const line = this.line();
    const scheduled = line.components.reduce((sum, entry) => sum + (entry.scheduled_debt ? entry.amount_cents : 0), 0);
    return line.net_cents + line.store_deduction_cents + scheduled - this.total();
  });

  protected pesos(cents: number) { return (cents / 100).toFixed(2); }
  protected cents(row: Row) { return Math.round(Number(row.amount) * 100) || 0; }
  protected interest(row: Row) { return Math.min(row.interest, this.cents(row)); }
  protected invalid(row: Row) {
    return !/^(?:\d+(?:\.\d{0,2})?|\.\d{1,2})$/.test(row.amount) || this.cents(row) > row.balance;
  }

  protected set(index: number, amount: string) {
    this.rows.update(rows => rows.map((row, i) => i === index ? { ...row, amount } : row));
  }

  protected all() {
    this.rows.update(rows => rows.map(row => ({ ...row, amount: this.pesos(row.balance) })));
  }

  protected submit() {
    if (!this.valid() || this.busy()) return;
    const mart = this.rows().find(row => row.id === 'mart');
    this.save.emit({
      mart_cents: mart ? this.cents(mart) : 0,
      payments: this.rows().filter(row => row.id !== 'mart' && this.cents(row) > 0)
        .map(row => ({ id: row.id, amount_cents: this.cents(row) })),
    });
  }
}
