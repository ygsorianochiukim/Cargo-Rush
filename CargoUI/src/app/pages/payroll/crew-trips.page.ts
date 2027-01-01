import { ChangeDetectionStrategy, ChangeDetectorRef, Component, computed, DestroyRef, ElementRef, inject, signal, viewChild } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { catchError, forkJoin, map, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CrewCutoffDeduction, CrewCutoffSalary, CrewCutoffTrip, CrewDeductionKind, PayPeriodOption, PayRun } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { IdentityService } from '../../services/identity/identity.service';
import { PayrollService } from '../../services/hr/payroll.service';
import { Card } from '../../shared/card';
import { cutoffRange } from '../../shared/billing-cutoff';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { TableView } from '../../shared/table-view';
import { printFile } from '../../shared/save-file';

type Seat = 'driver' | 'helper';

type CrewTripDetail = {
  seat: Seat;
  trip: CrewCutoffTrip;
  salary: number | null;
  pay: number | null;
  withheldReason: string | null;
};

interface CrewCutoffTotal {
  id: string;
  name: string;
  role: string;
  seats: Seat[];
  trips: CrewTripDetail[];
  salary: number | null;
  pay: number | null;
  employeeId: string | null;
  employeeNo?: string | null;
  deductions: CrewCutoffDeduction[];
  deducted: number;
  hasPayroll: boolean;
  payrollDraft?: boolean;
  scheduledDebt: number;
  storeDeduction: number;
  mart?: CrewCutoffSalary['mart'];
  martNote?: string;
  debtCarry?: number;
}

function martNote(person: CrewCutoffSalary): string | undefined {
  const mart = person.mart;
  if (!mart) return undefined;

  if (mart.transferred_cents > 0) return `${fmt.pesos(mart.transferred_cents)} Mart Utang transferred to loan`;
  if (mart.pending_transfer_cents > 0) return `${fmt.pesos(mart.pending_transfer_cents)} Mart Utang to loan on approval`;
  if (mart.cutoff_balance_cents > 0 && !person.run) return `${fmt.pesos(mart.cutoff_balance_cents)} Mart Utang awaiting payroll`;
  if (mart.cutoff_balance_cents > 0 && mart.deduction_cents === 0) return `${fmt.pesos(mart.cutoff_balance_cents)} Mart Utang outstanding`;
  if (mart.later_balance_cents > 0) return `${fmt.pesos(mart.later_balance_cents)} Mart Utang outside this payroll`;
  return undefined;
}

function summarizeCrew(trips: CrewCutoffTrip[], salaries: CrewCutoffSalary[], deductions: CrewCutoffDeduction[], run: PayRun | null): CrewCutoffTotal[] {
  const tripIndex = new Map(trips.map(trip => [trip.id, trip]));
  const byEmployee = new Map<string, CrewCutoffTotal>();
  for (const person of salaries) {
    if (!person.active_employee) continue;
    const seats = new Set(person.crew_roles);
    const details = person.trips.map(row => {
      seats.add(row.seat);
      return {
        seat: row.seat, salary: row.salary_cents, pay: row.pay_cents, withheldReason: row.withheld_reason,
        trip: { ...row, driver: tripIndex.get(row.id)?.driver ?? null, helpers: tripIndex.get(row.id)?.helpers ?? [] },
      };
    }).reverse();
    byEmployee.set(person.employee_id, {
      id: person.driver_id, name: person.name, role: seats.size > 1 ? 'Driver / Helper' : person.role_label,
      seats: [...seats], trips: details, salary: person.recorded_cents, pay: person.trip_pay_cents,
      employeeId: person.employee_id, employeeNo: person.employee_no,
      deductions: [], deducted: person.mart?.deduction_cents ?? 0,
      hasPayroll: false, scheduledDebt: person.scheduled_debt_due_cents ?? 0,
      storeDeduction: person.mart?.deduction_cents ?? 0, mart: person.mart, martNote: martNote(person),
    });
  }
  for (const deduction of deductions) {
    const person = byEmployee.get(deduction.employee_id);
    if (!person) continue;
    person.deductions.push(deduction);
    person.deducted += deduction.amount_cents;
  }

  for (const line of run?.lines ?? []) {
    const person = byEmployee.get(line.employee_id);
    if (!person) continue;

    person.hasPayroll = true;
    person.payrollDraft = run?.status === 'draft';
    if (!person.mart) {
      person.storeDeduction = line.store_deduction_cents;
    }
    person.debtCarry = line.debt_carried_forward_cents;
    if (line.components) {
      const recorded = new Map(person.deductions.map((row) => [row.id, row]));
      person.deductions = line.components.filter((component) => component.scheduled_debt).map((component): CrewCutoffDeduction => ({
          id: component.id,
          employee_id: line.employee_id,
          kind: component.name === 'Cash advance' ? 'cash_advance' : component.name === 'Other deduction' ? 'other' : 'loan',
          note: recorded.get(component.cutoff_deduction_id ?? '')?.note ?? component.name,
          amount_cents: component.amount_cents,
      }));
    }
    person.deducted = person.deductions.reduce((total, row) => total + row.amount_cents, person.storeDeduction);
  }

  // The salary report already orders by the employee's full surname, then first name.
  return [...byEmployee.values()];
}

@Component({
  selector: 'app-crew-trips',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, EmptyState, ErrorState, FormsModule, Icon, Modal, RouterLink, SkeletonRows, TableView],
  templateUrl: './crew-trips.page.html',
  styles: `
    .crew-register { display: none; }
    @media print {
      .crew-register { display: block; font-size: 9pt; color: #15273c; }
      .crew-register table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
      .crew-register tr { break-inside: avoid; }
      .crew-register th, .crew-register td { padding: 6px 4px; text-align: right; border-bottom: 1px solid #ced6df; }
      .crew-register tr > :first-child { text-align: left; }
      .crew-register td { white-space: nowrap; }
      .crew-register thead { display: table-header-group; }
      .crew-register tfoot { display: table-row-group; font-weight: bold; }
      .crew-payslip {
        max-width: none !important;
        padding: 0 !important;
        border: 0 !important;
        box-shadow: none !important;
        color: #000;
      }

      .crew-payslip thead { display: table-header-group; }
      .crew-payslip tr, .crew-payslip header, .crew-payslip dl { break-inside: avoid; }
      .crew-payslip h3 { break-after: avoid; }
    }
  `,
})
export class CrewTripsPage {
  private readonly router = inject(Router);
  private readonly changeDetector = inject(ChangeDetectorRef);
  protected readonly printing = signal(false);
  protected readonly printRole = signal<Seat | 'all'>('driver');
  protected readonly preparing = signal(false);
  protected readonly printError = signal('');
  protected readonly draftPeriod = signal<PayPeriodOption | null>(null);
  protected readonly payDate = signal('');
  protected readonly creating = signal(false);
  protected readonly draftError = signal('');
  private readonly payroll = inject(PayrollService);
  private readonly reports = inject(CrewPayReportService);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);
  protected readonly fmt = fmt;
  protected readonly cutoffRange = cutoffRange;
  protected readonly inputClass = 'h-10 rounded-control border border-cr-line bg-cr-surface px-3 text-sm';
  protected readonly canManage = computed(() => this.identity.has('payroll.manage'));
  protected readonly deductionLabels: Record<CrewDeductionKind, string> = { loan: 'Loan', cash_advance: 'Cash advance', other: 'Other' };
  protected readonly deductionKinds = Object.keys(this.deductionLabels) as CrewDeductionKind[];
  protected readonly deductionPerson = signal<CrewCutoffTotal | null>(null);
  protected readonly deductionKind = signal<CrewDeductionKind>('loan');
  protected readonly deductionAmount = signal<number | null>(null);
  protected readonly deductionNote = signal('');
  protected readonly deductionError = signal('');
  protected readonly savingDeduction = signal(false);
  protected readonly summary = signal<{ person: CrewCutoffTotal; period: PayPeriodOption } | null>(null);
  private readonly payslipLogo = viewChild<ElementRef<HTMLImageElement>>('payslipLogo');

  private readonly requestedMonth = signal(this.route.snapshot.queryParamMap.get('month') ?? '');
  protected readonly selectedStart = signal(this.route.snapshot.queryParamMap.get('cutoff'));
  protected readonly month = computed(() => String(this.periods()?.meta?.['month'] ?? this.requestedMonth()));
  private readonly periodReload = signal(0);
  private readonly cutoffEdge = signal<'first' | 'last' | null>(null);
  private readonly tripReload = signal(0);
  private readonly opened = signal<{ cutoff: string; person: string } | null>(null);

  protected readonly periodsState = toSignal(toObservable(computed(() => ({
    month: this.requestedMonth(), reload: this.periodReload(),
  }))).pipe(switchMap(({ month }) => this.payroll.periods(month).pipe(
    map((page) => ({ page, failed: false })),
    catchError(() => of({ page: null, failed: true })),
    startWith({ page: null, failed: false }),
  ))), { initialValue: { page: null, failed: false } });

  protected readonly periods = computed(() => this.periodsState().page);
  protected readonly period = computed(() => {
    const periods = this.periods()?.data ?? [];
    const edge = this.cutoffEdge();
    return periods.find((item) => item.start === this.selectedStart())
      ?? (edge === 'last' ? periods.at(-1) : edge === 'first' ? periods.at(0) : undefined)
      ?? periods.find((item) => item.suggested) ?? periods.at(0) ?? null;
  });

  protected readonly tripsState = toSignal(toObservable(computed(() => ({
    period: this.period(), reload: this.tripReload(),
  }))).pipe(switchMap(({ period }) => period === null ? of({ rows: null, run: null, failed: false }) :
    forkJoin({
      trips: this.reports.trips(period.start, period.end),
      salaries: this.reports.salaries(period.start, period.end),
      deductions: this.reports.deductions(period.start, period.end),
      run: this.payroll.list({ scope: 'crew', from: period.start, to: period.end }).pipe(
        map((page) => page.data.find(({ period_start, period_end }) => period_start === period.start && period_end === period.end) ?? null),
      ),
    }).pipe(
      map(({ trips, salaries, deductions, run }) => ({
        rows: summarizeCrew(trips, salaries, deductions, run),
        run,
        failed: false,
      })),
      catchError(() => of({ rows: null, run: null, failed: true })),
      startWith({ rows: null, run: null, failed: false }),
    ),
  )), { initialValue: { rows: null, run: null, failed: false } });

  protected readonly showZero = signal(false);
  protected readonly seat = signal<Seat>('driver');
  protected readonly groups = computed(() => {
    const people = this.tripsState().rows ?? [];
    const rowsFor = (seat: Seat) => people.filter(person => person.seats.includes(seat)).map(person => {
      const trips = person.trips.filter(detail => detail.seat === seat);
      const salary = trips.reduce((sum, detail) => sum + (detail.salary ?? 0), 0);
      const pay = person.pay === null ? null : trips.reduce((sum, detail) => sum + (detail.pay ?? 0), 0);
      return { ...person, id: seat + '-' + person.id, role: seat === 'driver' ? 'Driver' : 'Helper',
        trips, salary, pay, summary: person };
    }).filter(row => this.showZero() || row.salary !== 0);
    return [
      { seat: 'driver' as const, label: 'Drivers', rows: rowsFor('driver') },
      { seat: 'helper' as const, label: 'Helpers', rows: rowsFor('helper') },
    ];
  });
  protected readonly group = computed(() => this.groups().find(group => group.seat === this.seat())!);

  protected readonly register = computed(() => {
    const [drivers, helpers] = this.groups().map(group =>
      new Map(group.rows.map(row => [row.employeeId, row.salary])));
    const rows = (this.tripsState().rows ?? []).filter(person => (person.salary ?? 0) > 0).map(person => {
      const driver = drivers.get(person.employeeId) ?? 0;
      const helper = helpers.get(person.employeeId) ?? 0;
      return { person, amounts: [driver, helper, driver + helper] };
    });
    const headings = ['Driver salary', 'Helper salary', 'Recorded total'];
    const totals = headings.map((_, i) => rows.reduce((sum, row) => sum + (row.amounts[i] ?? 0), 0));
    return { rows, headings, totals };
  });

  protected printPayroll(): void {
    const run = this.tripsState().run;
    if (this.preparing()) return;
    this.printError.set('');
    if (run) {
      this.preparing.set(true);
      this.payroll.pdf(run.id, undefined, this.printRole()).pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: blob => {
          this.preparing.set(false);
          printFile(blob);
        },
        error: error => {
          this.preparing.set(false);
          this.printError.set(error.status === 422 ? 'No employees with positive basic pay in this group.' : 'Could not prepare payroll. Try again.');
        },
      });
      return;
    }
    if (!this.register().rows.length) return;
    this.printing.set(true);
    try {
      this.changeDetector.detectChanges();
      window.print();
    } finally {
      this.printing.set(false);
    }
  }

  protected prepareRun(period: PayPeriodOption): void {
    if (!this.canManage() || this.tripsState().run || !this.tripsState().rows) return;
    this.payDate.set(period.release);
    this.draftError.set('');
    this.draftPeriod.set(period);
  }

  protected createRun(): void {
    const period = this.draftPeriod();
    if (!period || period !== this.period() || !this.payDate() || this.creating() || !this.canManage() || this.tripsState().run) return;
    this.creating.set(true);
    this.draftError.set('');
    this.payroll.create({
      scope: 'crew', period_start: period.start, period_end: period.end, pay_date: this.payDate(),
    }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: run => {
        this.creating.set(false);
        this.draftPeriod.set(null);
        this.retryTrips();
        void this.router.navigate(['/payroll/crew/history'], {
          queryParams: { view: 'runs', cutoff: period.start, month: this.month(), run: run.id },
        });
      },
      error: response => {
        this.creating.set(false);
        this.draftError.set(response.error?.errors?.period_start?.[0] ?? response.error?.errors?.pay_date?.[0]
          ?? response.error?.message ?? 'Could not create the payroll draft. Refresh the cutoff and try again.');
      },
    });
  }

  protected chooseMonth(month: string, edge: 'first' | 'last' | null = null): void {
    if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) return;
    this.selectedStart.set(null);
    this.cutoffEdge.set(edge);
    this.requestedMonth.set(month);
  }

  protected moveCutoff(direction: -1 | 1): void {
    const options = this.periods()?.data ?? [];
    const index = options.findIndex((option) => option.start === this.period()?.start);
    if (index < 0) return;
    const next = options[index + direction];
    if (next) {
      this.selectedStart.set(next.start);
      return;
    }
    const month = new Date(this.month() + '-01T00:00:00Z');
    month.setUTCMonth(month.getUTCMonth() + direction);
    this.chooseMonth(month.toISOString().slice(0, 7), direction === -1 ? 'last' : 'first');
  }

  protected openDeduction(person: CrewCutoffTotal): void {
    this.deductionKind.set('loan');
    this.deductionAmount.set(null);
    this.deductionNote.set('');
    this.deductionError.set('');
    this.deductionPerson.set(person);
  }

  protected viewSummary(person: CrewCutoffTotal): void {
    const period = this.period();
    if (period) this.summary.set({ person, period });
  }

  protected async printSummary(): Promise<void> {
    const logo = this.payslipLogo()?.nativeElement;
    if (logo && !logo.complete && logo.decode) await logo.decode().catch(() => undefined);
    window.print();
  }

  protected saveDeduction(): void {
    const employeeId = this.deductionPerson()?.employeeId;
    const period = this.period();
    const amount = Math.round(Number(this.deductionAmount()) * 100);
    if (!employeeId || !period || this.savingDeduction() || !Number.isInteger(amount) || amount < 1 || amount > 100_000_000) return;

    this.savingDeduction.set(true);
    this.deductionError.set('');
    this.reports.addDeduction(employeeId, {
      from: period.start, to: period.end, kind: this.deductionKind(),
      amount_cents: amount, note: this.deductionNote().trim() || null,
    }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: () => {
        this.savingDeduction.set(false);
        this.deductionPerson.set(null);
        this.retryTrips();
      },
      error: (response) => {
        this.savingDeduction.set(false);
        this.deductionError.set(response.error?.message ?? 'Could not save the deduction.');
      },
    });
  }

  protected retryPeriods(): void {
    this.periodReload.update((version) => version + 1);
  }

  protected retryTrips(): void {
    this.tripReload.update((version) => version + 1);
  }

  protected expanded(person: string): boolean {
    const opened = this.opened();
    return opened?.person === person && opened.cutoff === this.period()?.start;
  }

  protected toggle(person: string): void {
    const cutoff = this.period()?.start;
    if (cutoff) this.opened.set(this.expanded(person) ? null : { cutoff, person });
  }
}
