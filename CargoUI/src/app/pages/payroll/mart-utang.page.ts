import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { catchError, map, of, startWith, switchMap, timer } from 'rxjs';

import { StoreCreditEmployee } from '../../models/hr/payroll.model';
import { StoreCreditService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';
import { EmployeeStoreCredits } from '../employees/employee-store-credits';

@Component({
  selector: 'app-mart-utang',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, EmployeeStoreCredits, ErrorState, RouterLink, SkeletonRows, TablePager],
  templateUrl: './mart-utang.page.html',
})
export class MartUtangPage {
  private readonly store = inject(StoreCreditService);
  private readonly identity = inject(IdentityService);
  protected readonly canManageProducts = computed(() => this.identity.has('payroll.manage'));
  protected readonly fmt = fmt;
  protected readonly selected = signal<StoreCreditEmployee | null>(null);
  protected readonly search = signal('');
  protected readonly index = signal(0);
  protected readonly size = signal(20);
  private readonly reload = signal(0);

  protected readonly state = toSignal(toObservable(computed(() => ({
    search: this.search().trim(), page: this.index() + 1, per_page: this.size(), reload: this.reload(),
  }))).pipe(switchMap(({ search, page, per_page }) => timer(200).pipe(
    switchMap(() => this.store.employees({ search, page, per_page })),
    map((result) => ({ rows: result.data, total: Number(result.meta?.['total'] ?? 0), failed: false })),
    catchError(() => of({ rows: null, total: 0, failed: true })),
    startWith({ rows: null, total: 0, failed: false }),
  ))), { initialValue: { rows: null, total: 0, failed: false } });

  protected find(search: string): void {
    this.index.set(0);
    this.search.set(search);
  }

  protected resize(size: number): void {
    this.index.set(0);
    this.size.set(size);
  }

  protected refresh(): void { this.reload.update((value) => value + 1); }

  protected closeLedger(open: boolean): void {
    if (open) return;
    this.selected.set(null);
    this.refresh();
  }
}
