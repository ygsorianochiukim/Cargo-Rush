import { ChangeDetectionStrategy, Component, input, model } from '@angular/core';

import { accountLabels, CashFlowSource } from '../models/finance/cash-flow-source.model';
import { BudgetSubcategoryField } from './budget-categories';
import { Field } from './field';

@Component({
  selector: 'app-cash-flow-source-field',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Field, BudgetSubcategoryField],
  host: { class: 'block @container' },
  template: `
    <div class="grid gap-3" [class]="source() ? '@min-[24rem]:grid-cols-2' : ''">
      <app-field label="Paid From" required [error]="error()">
        <select class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none"
          [value]="source()" [disabled]="disabled()" required (change)="source.set($any($event.target).value); subcategory.set('')">
          <option value="">Choose a balance</option>
          @for (account of accounts; track account) {
            <option [value]="account" [selected]="source() === account">{{ labels[account] }}</option>
          }
        </select>
      </app-field>
      @if (source(); as account) {
        <app-budget-subcategory [source]="account"
          [(value)]="subcategory" [disabled]="disabled()" [error]="subcategoryError()" />
      }
    </div>
  `,
})
export class CashFlowSourceField {
  readonly source = model<CashFlowSource | ''>('');
  readonly subcategory = model('');
  readonly subcategoryError = input<string | null>(null);
  protected readonly labels = accountLabels;
  protected readonly accounts = Object.keys(accountLabels) as CashFlowSource[];
  readonly disabled = input(false);
  readonly error = input<string | null>(null);
}
