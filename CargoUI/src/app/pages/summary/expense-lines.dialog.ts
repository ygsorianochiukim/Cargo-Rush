import { ChangeDetectionStrategy, Component, computed, effect, inject, input, model, signal } from '@angular/core';
import { Router } from '@angular/router';

import { DateRange, ExpenseLine, ExpenseLines } from '../../models/finance/finance.model';
import { FinanceService } from '../../services/finance/finance.service';
import { Column, DataTable } from '../../shared/data-table';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';
import { ErrorState } from '../../shared/states';
import { expenseCategoryName, expenseCategoryTotals } from '../expenses/expense-categories';

@Component({
  selector: 'app-expense-lines-dialog',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DataTable, ErrorState, Modal],
  template: `
    <app-modal
      [(open)]="open"
      title="Total expenses"
      [subtitle]="subtitle()"
      icon="wallet"
      size="lg"
    >
      @if (error()) {
        <app-error-state [message]="error()!" (retry)="load()" />
      } @else {
        @if (report(); as data) {
          <div class="mb-1 rounded-control bg-cr-tint/35 px-4 py-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <span class="text-sm font-semibold">Quarter total</span>
              <span class="cr-num text-xl font-semibold">{{ fmt.pesos(data.total_cents, data.currency) }}</span>
            </div>
            @if (categories().length) {
              <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Expense categories for the quarter">
                <button type="button" class="rounded-control border border-cr-line bg-cr-surface px-3 py-1.5 text-xs font-semibold"
                  [class.ring-1]="!category()" [class.ring-cr-blue]="!category()"
                  [attr.aria-pressed]="!category()" (click)="category.set('')">All categories</button>
                @for (item of categories(); track item.name) {
                  <button type="button" class="flex flex-wrap items-center gap-2 rounded-control border border-cr-line bg-cr-surface px-3 py-1.5 text-xs font-semibold"
                    [class.ring-1]="category() === item.name" [class.ring-cr-blue]="category() === item.name"
                    [attr.aria-pressed]="category() === item.name" (click)="category.set(item.name)">
                    {{ item.name }}
                    <span class="cr-num font-normal text-cr-ink-muted">{{ fmt.pesos(item.cents, data.currency) }}</span>
                  </button>
                }
              </div>
            }
          </div>
        }
        <app-data-table
          [columns]="columns"
          [rows]="rows()"
          [minWidth]="640"
          [compactFilters]="true"
          rowAction="Open"
          emptyIcon="wallet"
          emptyTitle="No expenses in this period"
          emptyBody="Nothing was spent, billed or paid out between these dates."
          searchPlaceholder="Search fuel, a plate, a supplier…"
          (open)="go($any($event))"
        />

      }
    </app-modal>
  `,
})
export class ExpenseLinesDialog {
  private readonly financeApi = inject(FinanceService);
  private readonly router = inject(Router);

  readonly open = model(false);
  readonly range = input.required<DateRange>();

  protected readonly report = signal<ExpenseLines | null>(null);
  protected readonly error = signal<string | null>(null);
  protected readonly category = signal('');
  protected readonly categories = computed(() => expenseCategoryTotals(this.report()?.lines ?? []));
  protected readonly rows = computed(() => {
    const category = this.category();
    const lines = this.report()?.lines;
    if (!lines) return null;
    return category ? lines.filter((line) => expenseCategoryName(line) === category) : lines;
  });

  protected readonly fmt = fmt;

  protected readonly subtitle = computed(
    () => `${fmt.date(this.range().from)} – ${fmt.date(this.range().to)}`,
  );

  protected readonly columns: Column<ExpenseLine>[] = [
    { label: 'Date', kind: 'num', value: (l) => fmt.date(l.date), date: (l) => l.date },
    { label: 'Category', kind: 'strong', value: expenseCategoryName, sub: (line) => [
      expenseCategoryName(line) !== line.kind ? line.kind : null,
      line.description,
    ].filter(Boolean).join(' · ') || null },
    { label: 'Truck', kind: 'muted', value: (l) => l.truck },
    { label: 'Amount', kind: 'num', value: (l) => fmt.pesos(l.amount_cents) },
  ];

  constructor() {
    effect(() => {
      if (this.open()) this.load();
    });
  }

  protected load(): void {
    this.category.set('');
    this.report.set(null);
    this.error.set(null);

    this.financeApi.expenseLines(this.range()).subscribe({
      next: (report) => this.report.set(report),
      error: () => this.error.set('Could not load the transactions. Check the connection and try again.'),
    });
  }

  protected go(line: ExpenseLine): void {
    this.open.set(false);

    switch (line.source) {
      case 'sheet':
        void this.router.navigate(['/monitoring']);
        break;
      case 'expense':
        void this.router.navigate(['/expenses'], { queryParams: { settle: line.record_id } });
        break;
      case 'fuel_log':
        void this.router.navigate(['/fuel']);
        break;
      case 'supplier_bill':
        void this.router.navigate(['/billing', line.record_id]);
        break;
      case 'payroll':
        void this.router.navigate([line.route ?? '/payroll'], { queryParams: { run: line.record_id } });
        break;
      case 'trucker_payout':
        void this.router.navigate(['/truckers']);
        break;
      case 'trip':
        void this.router.navigate(['/delivery-logs']);
        break;
    }
  }
}
