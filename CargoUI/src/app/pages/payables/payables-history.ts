import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, finalize, of, startWith, switchMap } from 'rxjs';
import { FinanceService } from '../../services/finance/finance.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';
import { matchesTableSearch, TableSearch } from '../../shared/table-search';

@Component({
  selector: 'app-payables-history',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, SkeletonRows, TableSearch, TablePager],
  templateUrl: './payables-history.html',
})
export class PayablesHistory {
  private readonly finance = inject(FinanceService);
  protected readonly fmt = fmt;
  protected readonly month = signal(new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit',
  }).format(new Date()));
  protected readonly category = signal('');
  protected readonly source = signal('');
  protected readonly search = signal('');
  protected readonly index = signal(0);
  protected readonly size = signal(10);
  protected readonly downloading = signal<string | null>(null);
  protected readonly failedDownload = signal<string | null>(null);

  protected download(id: string): void {
    if (this.downloading()) return;
    this.downloading.set(id);
    this.failedDownload.set(null);
    this.finance.downloadSettlement(id).pipe(finalize(() => this.downloading.set(null))).subscribe({
      error: () => this.failedDownload.set(id),
    });
  }
  private readonly reload = signal(0);
  protected readonly history = toSignal(toObservable(computed(() => ({
    month: this.month(), reload: this.reload(),
  }))).pipe(switchMap(({ month }) => this.finance.payablesHistory(month).pipe(
    catchError(() => of(false as const)), startWith(null),
  ))));
  private readonly rows = computed(() => this.history() || []);
  protected readonly categories = computed(() => [...new Set(this.rows().map(row => row.category))].sort());
  protected readonly sources = computed(() => [...new Set(this.rows().map(row => row.source))].sort());
  protected readonly filtered = computed(() => this.rows().filter(row =>
    (!this.category() || row.category === this.category()) && (!this.source() || row.source === this.source())
    && (!this.search() || matchesTableSearch([
      row.date, fmt.date(row.date), row.category, row.reference, row.detail, row.source, row.budget_subcategory, row.status,
      row.amount_cents, row.amount_cents / 100, fmt.pesos(row.amount_cents, row.currency),
    ].join(' '), this.search()))));
  protected readonly page = computed(() => this.filtered().slice(this.index() * this.size(), (this.index() + 1) * this.size()));
  protected readonly total = computed(() => this.filtered().reduce((sum, row) =>
    sum + (row.currency === 'PHP' ? row.amount_cents : 0), 0));

  protected chooseMonth(value: string): void {
    if (!value) return;
    this.month.set(value);
    this.refresh();
  }

  protected refresh(): void {
    this.index.set(0);
    this.search.set('');
    this.category.set('');
    this.source.set('');
    this.reload.update(value => value + 1);
  }
}
