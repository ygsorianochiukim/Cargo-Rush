import { ChangeDetectionStrategy, Component, computed, DestroyRef, ElementRef, inject, signal, viewChild } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { catchError, forkJoin, map, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CrewCutoffDeduction, CrewCutoffSalary, CrewCutoffTrip, CrewDeductionKind, CrewTripMember, PayPeriodOption, PayRun } from '../../models/hr/payroll.model';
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

type CrewTripDetail = {
  trip: CrewCutoffTrip;
  salary: number | null;
  pay: number | null;
  withheldReason: string | null;
};

interface CrewCutoffTotal {
  id: string;
  name: string;
  role: string;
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
  if (mart.later_balance_cents > 0) return `${fmt.pesos(mart.later_balance_cents)} Mart Utang after this cutoff`;
  return undefined;
}

function summarizeCrew(trips: CrewCutoffTrip[], salaries: CrewCutoffSalary[], deductions: CrewCutoffDeduction[], run: PayRun | null): CrewCutoffTotal[] {
  const payroll = new Map(salaries.map((person) => [person.driver_id, new Map(person.trips.map((trip) => [trip.id, trip]))]));
  const people = new Map<string, CrewCutoffTotal>(salaries.map((person) => [
    person.driver_id, {
      id: person.driver_id, name: person.name, role: person.role_label, trips: [],
      salary: null, pay: person.trip_pay_cents === null ? null : 0, employeeId: person.employee_id,
      employeeNo: person.employee_no,
      deductions: [], deducted: person.mart?.deduction_cents ?? 0,
      hasPayroll: false, scheduledDebt: person.scheduled_debt_due_cents ?? 0,
      storeDeduction: person.mart?.deduction_cents ?? 0, mart: person.mart, martNote: martNote(person),
    },
  ]));
  const addTrip = (crew: CrewTripMember, trip: CrewCutoffTrip, seat: 'Driver' | 'Helper') => {
    const reportTrip = payroll.get(crew.id)?.get(trip.id);
    const person = people.get(crew.id) ?? {
      id: crew.id, name: crew.name, role: seat, trips: [],
      salary: null, pay: null, employeeId: null, deductions: [], deducted: 0, storeDeduction: 0,
      hasPayroll: false, scheduledDebt: 0,
    };
    if (person.role !== seat) person.role = 'Driver / Helper';
    person.trips.push({
      trip, salary: crew.salary_cents, pay: reportTrip?.pay_cents ?? null,
      withheldReason: reportTrip?.withheld_reason ?? null,
    });
    if (crew.salary_cents !== null) person.salary = (person.salary ?? 0) + crew.salary_cents;
    if (reportTrip?.pay_cents != null) person.pay = (person.pay ?? 0) + reportTrip.pay_cents;
    people.set(crew.id, person);
  };

  for (const trip of trips) {
    if (trip.driver) addTrip(trip.driver, trip, 'Driver');
    for (const helper of trip.helpers) addTrip(helper, trip, 'Helper');
  }

  const byEmployee = new Map([...people.values()].map((person) => [person.employeeId, person]));
  for (const deduction of deductions) {
    const employee = deduction.employee;
    const id = employee?.driver_id ?? deduction.employee_id;
    const person = byEmployee.get(deduction.employee_id) ?? people.get(id) ?? {
      id, name: employee ? `${employee.first_name} ${employee.last_name}`.trim() : 'Archived crew member',
      role: 'Archived', trips: [], salary: null, pay: null, employeeId: deduction.employee_id,
      deductions: [], deducted: 0, storeDeduction: 0, hasPayroll: false, scheduledDebt: 0,
    };
    byEmployee.set(deduction.employee_id, person);
    person.deductions.push(deduction);
    person.deducted += deduction.amount_cents;
    people.set(person.id, person);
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
          kind: component.name === 'Cash advance' ? 'cash_advance' : 'loan',
          note: recorded.get(component.cutoff_deduction_id ?? '')?.note ?? component.name,
          amount_cents: component.amount_cents,
      }));
    }
    person.deducted = person.deductions.reduce((total, row) => total + row.amount_cents, person.storeDeduction);
  }

  return [...people.values()].sort((first, second) => first.name.localeCompare(second.name));
}

@Component({
  selector: 'app-crew-trips',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, EmptyState, ErrorState, FormsModule, Icon, Modal, RouterLink, SkeletonRows, TableView],
  templateUrl: './crew-trips.page.html',
  styles: `
    @media print {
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
        catchError(() => of(null)),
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
