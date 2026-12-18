import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { catchError, map, of, startWith, switchMap } from 'rxjs';

import { CrewCutoffSalary, PayPeriodOption } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { Card } from '../../shared/card';
import { FilterBar } from '../../shared/filter-bar';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-crew-salary-records',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, EmptyState, ErrorState, FilterBar, Icon, RouterLink, SkeletonRows, TableView],
  templateUrl: './crew-salary-records.html',
})
export class CrewSalaryRecords {
  private readonly reports = inject(CrewPayReportService);
  protected readonly fmt = fmt;

  readonly period = input.required<PayPeriodOption | null>();

  protected readonly opened = signal<string | null>(null);
  protected readonly role = signal('all');
  protected readonly showZeroBasicPay = signal(true);
  private readonly reload = signal(0);
  protected readonly records = toSignal(
    toObservable(computed(() => ({ period: this.period(), reload: this.reload() }))).pipe(
      switchMap(({ period }) => period === null ? of({ rows: null, failed: false }) : this.reports.salaries(period.start, period.end).pipe(
        map((rows) => ({ rows, failed: false })),
        catchError(() => of({ rows: null, failed: true })),
        startWith({ rows: null, failed: false }),
      )),
    ),
    { initialValue: { rows: null, failed: false } as { rows: CrewCutoffSalary[] | null; failed: boolean } },
  );

  protected readonly hasZeroBasicPay = computed(() =>
    this.records().rows?.some((member) => this.basicPay(member) === 0) ?? false,
  );

  private readonly rowsWithSelectedPay = computed(() => {
    const rows = this.records().rows;
    return rows === null || this.showZeroBasicPay() ? rows : rows.filter((member) => this.basicPay(member) !== 0);
  });

  protected readonly filters = computed(() => {
    const rows = this.rowsWithSelectedPay() ?? [];
    return [
      { value: 'all', label: 'All crew', count: rows.length },
      { value: 'Driver', label: 'Drivers', count: rows.filter((member) => member.role_label === 'Driver').length },
      { value: 'Helper', label: 'Helpers', count: rows.filter((member) => member.role_label === 'Helper').length },
    ];
  });

  protected readonly visibleCrew = computed(() => {
    const rows = this.rowsWithSelectedPay();
    const role = this.role();
    return rows === null || role === 'all' ? rows : rows.filter((member) => member.role_label === role);
  });

  private basicPay(member: CrewCutoffSalary): number | null {
    return member.run === null ? member.trip_pay_cents : member.run.basic_cents ?? null;
  }

  protected retry(): void {
    this.reload.update((value) => value + 1);
  }

  protected toggle(id: string): void {
    const key = `${this.period()?.start}:${id}`;
    this.opened.update((selected) => selected === key ? null : key);
  }

  protected expanded(id: string): boolean {
    return this.opened() === `${this.period()?.start}:${id}`;
  }
}
