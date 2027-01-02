import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { catchError, map, of, switchMap } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { cutoffDate } from '../../shared/billing-cutoff';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';

const categories = {
  cash_advance: 'Cash advance',
  loan: 'Employee loan',
  crew_loan: 'Crew balance loan',
  mart_loan: 'Mart loan',
  mart: 'Mart Utang',
};

interface PaymentAmounts {
  principal_cents: number;
  interest_cents: number;
  amount_cents: number;
}

interface PaymentReport {
  paid: PaymentAmounts & { count: number };
  approved: PaymentAmounts & { count: number };
  can_see_names: boolean;
  entries: (PaymentAmounts & {
    id: string;
    on: string;
    employee: string | null;
    reference: string | null;
    category: keyof typeof categories;
    installment: number | null;
    term: number | null;
    remaining_cents: number | null;
  })[];
}

interface Filters {
  month: string;
  status: 'paid' | 'approved';
  interest_only: number;
  kind: string;
  page: number;
  per_page: number;
}

const initial: Filters = { month: '', status: 'paid', interest_only: 0, kind: '', page: 1, per_page: 10 };

@Component({
  selector: 'app-coop-dashboard',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterLink, EmptyState, ErrorState, Icon, SkeletonRows, TablePager],
  templateUrl: './coop-dashboard.page.html',
})
export class CoopDashboardPage {
  private readonly api = inject(ApiService);
  protected readonly fmt = fmt;
  protected readonly date = cutoffDate;
  protected readonly categories = categories;
  protected readonly options = Object.entries(categories);
  protected readonly filters = signal(initial);
  // Keep the last result and its query together until the replacement arrives.
  // Unmounting the list during a request collapses the shell's scroll range.
  protected readonly report = toSignal(toObservable(this.filters).pipe(
    switchMap(query => this.api.get<PaymentReport>('finance/coop/dashboard', query).pipe(
      map(data => ({ query, data })),
      catchError(() => of({ query, data: null })),
    )),
  ));

  protected readonly loading = computed(() => this.report()?.query !== this.filters());

  protected reload(): void {
    this.filters.update(query => ({ ...query }));
  }

  protected change(values: Partial<Filters>): void {
    this.filters.update(prev => {
      const next = { ...prev, page: 1, ...values };
      return (Object.keys(next) as (keyof Filters)[]).every(key => next[key] === prev[key]) ? prev : next;
    });
  }

  protected reset(): void {
    this.filters.set({ ...initial });
  }
}
