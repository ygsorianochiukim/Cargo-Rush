import { ChangeDetectionStrategy, Component, computed, inject, input, output, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, of, startWith, switchMap } from 'rxjs';
import { PayRunLine } from '../../models/hr/payroll.model';
import { PayrollService } from '../../services/hr/payroll.service';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-crew-trip-history',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Modal, ErrorState, SkeletonRows, TableView],
  templateUrl: './crew-trip-history.html',
})
export class CrewTripHistory {
  readonly line = input.required<PayRunLine>();
  readonly closed = output<void>();
  private readonly payroll = inject(PayrollService);
  protected readonly fmt = fmt;
  protected readonly selected = signal('');
  protected readonly retry = signal(0);
  protected readonly records = toSignal(toObservable(computed(() => ({
    id: this.line().id, retry: this.retry(),
  }))).pipe(switchMap(({ id }) => this.payroll.crewTripHistory(id).pipe(
    catchError(() => of(false as const)), startWith(null),
  ))));
  protected readonly record = computed(() => (this.records() || [])
    .find(row => row.id === (this.selected() || this.line().id)));
}
