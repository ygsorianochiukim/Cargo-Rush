import { ChangeDetectionStrategy, Component, input, output, signal } from '@angular/core';
import type { PayPeriodOption } from '../models/hr/payroll.model';
import { accountLabels, CashFlowSource, FundRelease } from '../models/finance/cash-flow-source.model';
import { CashFlowSourceField } from './cash-flow-source-field';
import type { PayrollFundRequest } from '../services/hr/payroll.service';
import { cutoffRange } from './billing-cutoff';
import { fmt } from './format';
import { Modal } from './modal';

@Component({
  selector: 'app-payroll-request-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Modal, CashFlowSourceField],
  template: `
    @let row = request();
    <app-modal [open]="true" [title]="review() ? 'Review request' : 'Confirm disbursement'" icon="wallet"
      [locked]="busy()" (openChange)="dismissed.emit()">
      <div class="rounded-control bg-cr-tint px-4 py-3">
        <p class="text-sm text-cr-ink-muted">{{ row.kind === 'loan' ? 'Loan' : 'Cash Advance' }}</p>
        <strong class="cr-num text-2xl">{{ fmt.pesos(row.amount_cents) }}</strong>
      </div>
      <dl class="my-4 grid grid-cols-[auto_minmax(0,1fr)] gap-x-5 gap-y-2 text-sm [&_dd]:text-right [&_dd]:font-semibold [&_dd]:break-words [&_dt]:text-cr-ink-muted">
        <dt>Recipient</dt><dd>{{ row.employee ? row.employee.first_name + ' ' + row.employee.last_name : row.requester.name }}</dd>
        @if (row.employee && row.requester) { <dt>Requested by</dt><dd>{{ row.requester.name }}</dd> }
        @if (!review()) {
          @if (period(); as p) { <dt>Payroll cutoff</dt><dd>{{ cutoffRange(p.start, p.end) }}</dd> }
        }
        @if (row.loan_term) {
          <dt>Repayment term</dt><dd>{{ row.loan_term }} {{ row.loan_term === 1 ? 'cutoff' : 'cutoffs' }}</dd>
          @if (row.rate_bp != null) { <dt>Interest per cutoff</dt><dd>{{ row.rate_bp / 100 }}%</dd> }
        }
        @if (row.note) { <dt>Note</dt><dd class="whitespace-pre-wrap">{{ row.note }}</dd> }
      </dl>
      @if (!review()) {
        @if (row.kind === 'cash_advance') {
          <p class="mb-3 rounded-control bg-cr-blue/10 px-3 py-2 text-sm" role="status">
            Release <strong>{{ fmt.pesos(row.amount_cents) }}</strong> from the <strong>COOP</strong> cash advance budget.
          </p>
        } @else {
          <app-cash-flow-source-field class="mb-3" [(source)]="source" [(subcategory)]="subcategory" [disabled]="busy()" />
        }
        <label class="grid gap-1 text-sm font-semibold">Payment Reference
          <input #ref required maxlength="120" [disabled]="busy()" (input)="reference.set(ref.value)"
            class="h-10 rounded-control border border-cr-line bg-cr-surface px-3" />
        </label>
        @if (source(); as account) {
          @if (subcategory()) {
            <p class="mt-3 break-words text-sm" role="status">
              Release <strong>{{ fmt.pesos(row.amount_cents) }}</strong> from
              <strong>{{ labels[account] }} · {{ subcategory() }}</strong>.
            </p>
          }
        }
      }
      @if (failure(); as message) {
        <p role="alert" class="mt-3 rounded-control bg-cr-red-bg p-3 text-sm text-cr-red">{{ message }}</p>
      }
      <div modal-footer class="flex flex-wrap justify-end gap-2 text-sm font-semibold">
        <button type="button" class="rounded-control border border-cr-line px-3 py-2" [disabled]="busy()" (click)="dismissed.emit()">Cancel</button>
        @if (review()) {
          <button type="button" class="rounded-control border border-cr-line px-3 py-2 text-cr-red" [disabled]="busy()" (click)="decision.emit('declined')">Decline</button>
          <button type="button" class="rounded-control bg-cr-blue px-4 py-2 text-white" [disabled]="busy()" (click)="decision.emit('approved')">Approve</button>
        } @else {
          <button type="button" class="rounded-control bg-cr-blue px-4 py-2 text-white disabled:opacity-50"
            [disabled]="busy() || !period() || !reference().trim() || (row.kind === 'loan' && (!source() || !subcategory()))" (click)="confirm()">
            {{ busy() ? 'Recording…' : 'Confirm disbursement' }}
          </button>
        }
      </div>
    </app-modal>
  `,
})
export class PayrollRequestDialog {
  readonly request = input.required<PayrollFundRequest>();
  readonly review = input(false);
  readonly period = input<PayPeriodOption | null | undefined>();
  readonly busy = input(false);
  readonly failure = input('');
  readonly dismissed = output<void>();
  readonly confirmed = output<FundRelease>();
  readonly decision = output<'approved' | 'declined'>();
  protected readonly reference = signal('');
  protected readonly source = signal<CashFlowSource | ''>('');
  protected readonly subcategory = signal('');
  protected readonly labels = accountLabels;
  protected readonly fmt = fmt;
  protected readonly cutoffRange = cutoffRange;

  protected confirm(): void {
    const advance = this.request().kind === 'cash_advance';
    const source = advance ? 'coop' : this.source();
    const category = advance ? 'Cash Advance' : this.subcategory();
    if (!source || !category || !this.reference().trim() || !this.period() || this.busy()) return;
    this.confirmed.emit({ funding_source: source, budget_subcategory: category, payment_reference: this.reference().trim() });
  }
}
