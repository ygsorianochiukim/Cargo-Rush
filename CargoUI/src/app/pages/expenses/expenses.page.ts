import { ChangeDetectionStrategy, Component, computed, effect, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { catchError, map, of, startWith, Subject, switchMap } from 'rxjs';

import {
  Expense,
  ExpenseCategory,
  ExpenseReport,
  PAY_SCHEDULES,
  PaySchedule,
} from '../../models/expense/expense.model';
import { ExpenseLine, ExpenseOverview } from '../../models/finance/finance.model';
import { expenseSpec } from '../../services/expense/expense.form';
import { ExpenseService } from '../../services/expense/expense.service';
import { IdentityService } from '../../services/identity/identity.service';
import { BarRow, BarRows } from '../../shared/bar-rows';
import { Card } from '../../shared/card';
import { Confirm } from '../../shared/confirm';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { FilterBar, FilterOption } from '../../shared/filter-bar';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { recordList } from '../../shared/record-list';
import { RecordDialog } from '../../shared/record-dialog';
import { ErrorState } from '../../shared/states';

import { TableView } from '../../shared/table-view';

import { allPages } from '../../services/shared/all-pages';
import { expenseCategoryName, expenseCategoryTotals } from './expense-categories';
import { ScheduledExpenses } from './scheduled-expenses';

const PAYMENT_COLORS = new Map([
  ['Credit card', 'bg-cr-warning-bg text-amber-900'],
  ['Cash on hand', 'bg-cr-success-bg text-cr-success'],
  ['Checking', 'bg-cr-tint text-cr-blue'],
  ['Savings', 'bg-violet-50 text-violet-800'],
]);
const SETTLED_CARD = 'Credit card · settled from ';

function paymentMethodPill({ paid_with }: ExpenseLine) {
  if (!paid_with) return null;
  const label = paid_with.startsWith(SETTLED_CARD) ? 'Credit card' : paid_with;
  return { label, className: 'text-xs ' + (PAYMENT_COLORS.get(label) ?? 'bg-cr-line/60 text-cr-ink') };
}

const VIEWS = [
  { key: 'overview', label: 'Overview', finance: true },
  { key: 'entries', label: 'Recorded Expenses', finance: false },
  { key: 'payments', label: 'Truck Payments', finance: true },
  { key: 'scheduled', label: 'Scheduled Bills', finance: false },
  { key: 'categories', label: 'Categories', finance: false },
] as const;

@Component({
  selector: 'app-expenses',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TableView, BarRows, Card, DataTable, Field, FilterBar, Icon, ErrorState, ReactiveFormsModule, RouterLink, ScheduledExpenses],
  templateUrl: './expenses.page.html',
})
export class ExpensesPage {
  private readonly expensesApi = inject(ExpenseService);
  private readonly confirm = inject(Confirm);
  private readonly fb = inject(FormBuilder);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly identity = inject(IdentityService);
  private readonly records = inject(RecordDialog);

  private settleId: string | null = this.route.snapshot.queryParamMap.get('settle');

  protected readonly fmt = fmt;

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  private readonly spec = expenseSpec();

  protected readonly list = recordList<Expense>(this.spec, () =>
    allPages((page) => this.expensesApi.list(page)),
  );

  protected readonly schedule = signal<PaySchedule | 'all'>('all');

  protected readonly scheduleFilters = computed<FilterOption[]>(() => {
    const rows = this.list.rows() ?? [];

    return [
      { value: 'all', label: 'All', count: rows.length },
      ...PAY_SCHEDULES.map((s) => ({
        value: s.value,
        label: s.label,
        count: rows.filter((r) => r.pay_schedule === s.value).length,
      })),
    ];
  });

  protected readonly rows = computed(() => {
    const rows = this.list.rows();
    const schedule = this.schedule();
    const category = this.recordedCategory();

    if (rows === null) return null;

    return rows.filter((row) => (schedule === 'all' || row.pay_schedule === schedule)
      && (!category || row.category_id === category));
  });

  protected readonly report = signal<ExpenseReport | null>(null);

  private readonly range = signal<{ from: string; to: string } | null>(null);
  private readonly refreshOverview = new Subject<void>();
  private readonly selectedView = signal<(typeof VIEWS)[number]['key'] | null>(this.settleId ? 'entries' : null);
  protected readonly views = computed(() => VIEWS.filter((view) => !view.finance || this.identity.can('finance.view')));
  protected readonly view = computed(() => this.selectedView() ?? this.views()[0].key);
  protected readonly archiveNotice = signal('');
  protected readonly canArchiveLine = (line: ExpenseLine) => line.source === 'expense' && !!line.record_id;
  protected readonly overviewLabel = (line: ExpenseLine) =>
    [line.kind, line.description, fmt.date(line.date), fmt.pesos(line.amount_cents)].filter(Boolean).join(' ');
  protected readonly canManage = computed(() => this.identity.can('expenses.manage'));
  private readonly showOverview = computed(() => this.view() === 'overview' || this.view() === 'payments');
  protected readonly overview = toSignal(
    toObservable(computed(() => ({ visible: this.showOverview(), range: this.range() }))).pipe(
      switchMap(({ visible, range }) => visible ? this.refreshOverview.pipe(
        startWith(undefined),
        switchMap(() => this.expensesApi.overview(range ?? undefined).pipe(
          map((report) => ({ report, failed: false })),
          catchError(() => of({ report: null, failed: true })),
          startWith({ report: null, failed: false }),
        )),
      ) : of({ report: null, failed: false })),
    ),
    { initialValue: { report: null as ExpenseOverview | null, failed: false } },
  );
  protected readonly dates = computed(() =>
    this.range() ?? this.overview().report?.range ?? this.report()?.range ?? null,
  );
  protected readonly expenseCategory = signal('');
  protected readonly recordedCategory = signal('');
  protected readonly overviewCategories = computed(() => expenseCategoryTotals(this.overview().report?.lines ?? []));
  protected readonly overviewRows = computed(() => {
    const lines = this.overview().report?.lines;
    const category = this.expenseCategory();
    return lines?.filter((line) => !category || expenseCategoryName(line) === category) ?? null;
  });
  protected readonly overviewColumns: Column<ExpenseLine>[] = [
    { label: 'Date', width: '13%', value: (line) => fmt.date(line.date) },
    { label: 'Category', kind: 'strong', value: expenseCategoryName },
    { label: 'Details', width: '27%', value: (line) => line.description },
    { label: 'Truck', width: '11%', value: (line) => line.truck },
    {
      label: 'Payment Method',
      pill: paymentMethodPill,
      sub: ({ paid_with, budget_subcategory, credit_card_label }) => [
        credit_card_label,
        paid_with?.startsWith(SETTLED_CARD) ? 'Settled from ' + paid_with.slice(SETTLED_CARD.length) : null,
        budget_subcategory,
      ].filter(Boolean).join(' · ') || null,
    },
    { label: 'Amount', width: '14%', kind: 'num', value: (line) => fmt.pesos(line.amount_cents) },
  ];
  protected readonly truckPaymentColumns: Column<ExpenseOverview['truck_payments'][number]>[] = [
    { label: 'Payment date', value: (payment) => fmt.date(payment.date) },
    { label: 'Paid to', kind: 'strong', value: (payment) => payment.payee, sub: (payment) => payment.reference },
    { label: 'Status', pill: (payment) => ({ label: payment.status === 'paid' ? 'Paid' : 'Pending', on: payment.status === 'paid' }) },
    { label: 'Amount', kind: 'num', value: (payment) => fmt.pesos(payment.amount_cents) },
  ];
  protected readonly isThisMonth = computed(() => this.range() === null);
  protected readonly categories = signal<ExpenseCategory[] | null>(null);
  protected readonly categoryNotice = signal<string | null>(null);
  protected readonly managingCategories = signal(false);

  protected readonly categoryForm = this.fb.group({
    name: ['', Validators.required],
    description: [''],
  });

  constructor() {
    this.refreshReport();
    this.refreshCategories();
    this.records.savedFor(this.spec).pipe(takeUntilDestroyed()).subscribe(() => this.refreshReport());
    this.records.deletedFor(this.spec).pipe(takeUntilDestroyed()).subscribe(() => {
      this.archiveNotice.set('Expense archived.');
      this.refreshReport();
    });

    effect(() => {
      const rows = this.list.rows();

      if (this.settleId === null || rows === null) return;

      const expense = rows.find((row) => row.id === this.settleId);

      this.settleId = null;
      void this.router.navigate([], { relativeTo: this.route, queryParams: {}, replaceUrl: true });

      if (expense) this.list.edit(expense);
    });
  }

  protected setRange(end: 'from' | 'to', value: string): void {
    const current = this.dates();

    if (!value || !current) return;

    this.range.set({ ...current, [end]: value });
    this.expenseCategory.set('');
    this.refreshReport();
  }

  protected resetRange(): void {
    this.range.set(null);
    this.expenseCategory.set('');
    this.refreshReport();
  }

  protected refreshReport(): void {
    this.refreshOverview.next();
    this.expensesApi.report(this.range() ?? undefined).subscribe({
      next: (report) => this.report.set(report),
      error: () => this.report.set(null),
    });
  }

  protected selectView(view: (typeof VIEWS)[number]['key']): void {
    this.selectedView.set(view);
  }

  protected archiveOverviewLine(line: ExpenseLine): void {
    if (!this.canManage() || !this.canArchiveLine(line) || !line.record_id) return;
    const expense = this.list.rows()?.find(row => row.id === line.record_id);
    if (expense) this.archive(expense);
    else this.expensesApi.find(line.record_id).subscribe({
      next: record => this.archive(record),
      error: () => {
        this.archiveNotice.set('Could not load this expense. The overview has been refreshed.');
        this.refreshReport();
      },
    });
  }

  protected archive(expense: Expense): void {
    if (!this.canManage()) return;
    this.archiveNotice.set('');
    void this.list.remove(expense);
  }

  protected openOverviewLine(line: ExpenseLine): void {
    switch (line.source) {
      case 'expense': {
        this.selectView('entries');
        const expense = this.list.rows()?.find((row) => row.id === line.record_id);
        if (expense) this.list.edit(expense);
        else if (line.record_id) this.expensesApi.find(line.record_id).subscribe({
          next: (record) => this.list.edit(record),
          error: () => this.refreshReport(),
        });
        break;
      }
      case 'payroll':
        void this.router.navigate([line.route ?? '/payroll'], { queryParams: { run: line.record_id } });
        break;
      case 'sheet':
        void this.router.navigate(['/monitoring']);
        break;
      case 'trip':
        void this.router.navigate(['/delivery-logs']);
        break;
      case 'fuel_log':
        void this.router.navigate(['/fuel']);
        break;
      case 'supplier_bill':
        void this.router.navigate(['/billing', line.record_id]);
        break;
    }
  }

  private refreshCategories(): void {
    this.expensesApi.categories().subscribe({
      next: (rows) => this.categories.set(rows),
      error: () => this.categories.set(null),
    });
  }

  protected readonly spendBars = computed<BarRow[]>(() => {
    const rows = this.report()?.categories ?? [];
    const currency = this.report()?.currency ?? 'PHP';
    const largest = Math.max(...rows.map((row) => row.amount_cents), 1);

    return rows.map((row) => ({
      key: row.category.id,
      label: row.category.name,
      value: fmt.money(row.amount_cents, currency),
      pct: Math.round((row.amount_cents / largest) * 100),
      tone: 'expense' as const,
      rows: [
        { label: 'Entries', value: String(row.entry_count) },
        {
          label: 'Share',
          value: `${Math.round((row.amount_cents / Math.max(1, this.report()?.total_cents ?? 1)) * 100)}%`,
        },
      ],
    }));
  });

  protected readonly label = (expense: Expense) =>
    `${expense.category_name ?? 'expense'} of ${fmt.pesos(expense.amount_cents, expense.currency)}`;

  protected readonly columns: Column<Expense>[] = [
    {
      label: 'Category',
      kind: 'strong',
      value: (e) => e.category_name,
      sub: (e) => e.trip_reference ?? e.asset_tag ?? e.note,
    },
    { label: 'Date', kind: 'num', value: (e) => fmt.date(e.date), date: (e) => e.date,
      sub: (e) => e.scheduled_due_on ? 'Scheduled bill · Due ' + fmt.date(e.scheduled_due_on) : null },
    {
      label: 'Paid to',
      value: (e) => e.supplier_name ?? e.payee,
      sub: (e) => e.driver_name,
    },
    { label: 'Paid with', value: (e) => e.payment_source_label,
      sub: (e) => [e.credit_card_label, e.budget_subcategory, e.reference].filter(Boolean).join(' · ') || null },
    { label: 'Paid', value: (e) => e.pay_schedule_label },
    { label: 'Amount', kind: 'num', value: (e) => fmt.pesos(e.amount_cents, e.currency) },
    {
      label: 'VAT',
      pill: (e) => ({ label: e.is_vatable ? 'VAT-able' : 'Non-VAT', on: e.is_vatable }),
      sub: (e) => (e.is_vatable ? `${fmt.money(e.vat_cents, e.currency)} input VAT` : null),
    },
    { label: 'Status', kind: 'status', status: (e) => e.status },
  ];

  protected addCategory(): void {
    if (this.categoryForm.invalid) {
      this.categoryForm.markAllAsTouched();

      return;
    }

    const { name, description } = this.categoryForm.getRawValue();

    this.expensesApi
      .createCategory({ name: String(name), description: description || null })
      .subscribe({
        next: () => {
          this.categoryForm.reset({ name: '', description: '' });
          this.categoryNotice.set(null);
          this.refreshCategories();
        },
        error: () => this.categoryNotice.set('Could not add that category.'),
      });
  }

  protected async removeCategory(category: ExpenseCategory): Promise<void> {
    const ok = await this.confirm.ask({
      title: `Delete ${category.name}?`,
      body: 'A category with spend filed against it is switched off instead.',
      confirmLabel: 'Delete category',
      danger: true,
    });

    if (!ok) return;

    this.expensesApi.removeCategory(category.id).subscribe({
      next: () => {
        this.expensesApi.categories().subscribe((rows) => {
          this.categories.set(rows);

          const survivor = rows.find((row) => row.id === category.id);

          this.categoryNotice.set(
            survivor
              ? `${category.name} has expenses filed against it, so it was switched off rather than deleted.`
              : null,
          );
        });
      },
      error: () => this.categoryNotice.set('Could not remove that category.'),
    });
  }

  protected toggleCategory(category: ExpenseCategory): void {
    const next = category.status === 'active' ? 'inactive' : 'active';

    this.expensesApi.updateCategory(category.id, { status: next }).subscribe({
      next: () => this.refreshCategories(),
      error: () => this.categoryNotice.set('Could not change that category.'),
    });
  }
}
