import { ChangeDetectionStrategy, Component, input, model } from '@angular/core';

import { CashFlowSource } from '../models/finance/cash-flow-source.model';
import { Field } from './field';

@Component({
  selector: 'app-cash-flow-source-field',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Field],
  template: `
    <app-field label="Paid from" required [error]="error()">
      <select class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none"
        [value]="source()" [disabled]="disabled()" (change)="source.set($any($event.target).value)">
        <option value="">Choose a balance</option>
        <option value="checking">Checking</option>
        <option value="cash_on_hand">Cash on hand</option>
        <option value="savings">Savings</option>
      </select>
    </app-field>
  `,
})
export class CashFlowSourceField {
  readonly source = model<CashFlowSource | ''>('');
  readonly disabled = input(false);
  readonly error = input<string | null>(null);
}
