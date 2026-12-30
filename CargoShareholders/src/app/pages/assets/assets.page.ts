import { CurrencyPipe, DatePipe, DecimalPipe, TitleCasePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { BehaviorSubject, catchError, debounceTime, distinctUntilChanged, of, startWith, Subject, switchMap } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';
import type { AssetTotals } from '../overview/shareholder-dashboard.model';

interface AssetRegister {
  totals: AssetTotals;
  page: number;
  last_page: number;
  per_page: number;
  records: {
    id: string;
    name: string;
    tag: string | null;
    category: string | null;
    purchased_on: string | null;
    condition: string;
    status: string;
    cost_cents: number | null;
  }[];
}

@Component({
  selector: 'app-shareholder-assets',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, CurrencyPipe, DatePipe, DecimalPipe, Icon, TitleCasePipe],
  templateUrl: './assets.page.html',
  styleUrls: ['../../shared/report-controls.css', './assets.page.css'],
})
export class AssetsPage {
  private readonly api = inject(ApiService);
  private readonly requests = new BehaviorSubject({ search: '', sort: 'newest', page: 1, per_page: 5 });
  protected readonly terms = new Subject<string>();
  protected readonly search = signal('');
  protected readonly result = toSignal(this.requests.pipe(
    switchMap(query => this.api.get<AssetRegister>('shareholders/assets', query).pipe(
      catchError(() => of('error' as const)),
      startWith(null),
    )),
  ));

  constructor() {
    this.terms.pipe(debounceTime(250), distinctUntilChanged(), takeUntilDestroyed()).subscribe(term => {
      this.search.set(term);
      this.load(1);
    });
  }

  protected load(page = this.requests.value.page, sort = this.requests.value.sort, per_page = this.requests.value.per_page): void {
    this.requests.next({ page, search: this.search(), sort, per_page });
  }
}
