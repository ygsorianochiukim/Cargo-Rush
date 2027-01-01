import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { map } from 'rxjs';

import { PayrollDeductions } from './payroll-deductions';
import { MoneyInput } from '../../shared/money-input';
import {
  DebtKind,
  DeductionPlan,
  PayComponent,
  PayPeriodOption,
  PayrollCalendar,
  PayrollScope,
  PayRun,
  PayRunLine,
  PayRunLinePayload,
  PayslipComponent,
  PayslipTrip,
} from '../../models/hr/payroll.model';
import { CompanyService } from '../../services/identity/company.service';
import { IdentityService } from '../../services/identity/identity.service';
import { PayComponentService, PayrollService } from '../../services/hr/payroll.service';
import { ResponseAlerts } from '../../services/shared/response-alert.service';
import { Card } from '../../shared/card';
import { Confirm } from '../../shared/confirm';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { FilterBar } from '../../shared/filter-bar';
import { fmt } from '../../shared/format';
import { FileDelivery, deliverFile } from '../../shared/save-file';
import { Icon } from '../../shared/icon';
import { PayrollSettleDialog } from '../payables/payroll-settle-dialog';
import { Modal } from '../../shared/modal';
import { EmptyState, ErrorState } from '../../shared/states';

type View = 'simple' | 'register';

interface Part {
  label: string;
  why: string;
  cents: number;
  field: keyof PayRunLinePayload | null;
  signed?: boolean;
}

import { TableView } from '../../shared/table-view';

import { allPages } from '../../services/shared/all-pages';
import { CrewSalaryRecords } from './crew-salary-records';
import { CrewTripHistory } from './crew-trip-history';

@Component({
  selector: 'app-payroll',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [PayrollDeductions, PayrollSettleDialog, MoneyInput, TableView, Card, DataTable, Field, FilterBar, Icon, Modal, EmptyState, ErrorState, CrewSalaryRecords, CrewTripHistory, NgTemplateOutlet, RouterLink],
  templateUrl: './payroll.page.html',
})
export class PayrollPage {
  private readonly payroll = inject(PayrollService);
  private readonly alerts = inject(ResponseAlerts);
  private readonly components = inject(PayComponentService);
  private readonly confirm = inject(Confirm);
  private readonly company = inject(CompanyService);
  private readonly identity = inject(IdentityService);
  private readonly route = inject(ActivatedRoute);
  private linkedRunId = this.route.snapshot.queryParamMap.get('run');
  private readonly linkedCutoff = this.route.snapshot.queryParamMap.get('cutoff');
  private periodRequest = 0;
  private runRequest = 0;

  protected readonly fmt = fmt;

  protected readonly scope = toSignal(
    this.route.data.pipe(map((data) => (data['scope'] === 'crew' ? 'crew' : 'office') as PayrollScope)),
    { initialValue: (this.route.snapshot.data['scope'] === 'crew' ? 'crew' : 'office') as PayrollScope },
  );

  protected readonly isCrew = computed(() => this.scope() === 'crew');
  protected readonly crewView = signal<'salaries' | 'runs' | 'history'>(
    this.linkedRunId || this.route.snapshot.queryParamMap.get('view') === 'runs' ? 'runs'
      : this.route.snapshot.queryParamMap.get('view') === 'history' ? 'history' : 'salaries',
  );
  protected readonly showSalaryRecords = computed(() => this.isCrew() && this.crewView() === 'salaries');
  protected readonly showRunHistory = computed(() => this.isCrew() && this.crewView() === 'history');
  protected readonly filterRunsByCutoff = signal(this.linkedRunId === null || this.linkedCutoff !== null);
  protected readonly officeDraftOpen = signal(false);
  protected readonly officeDraftError = signal('');
  protected readonly canManagePayroll = computed(() => this.identity.has('payroll.manage'));

  protected readonly nobodyCopy = computed(() =>
    this.isCrew()
      ? 'Check the active company drivers and helpers for this cutoff, then rebuild the run.'
      : 'Check which employees had an office or other non-crew position by the end of this cutoff.',
  );

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly cellClass =
    'h-8 w-24 rounded-control border border-cr-line bg-cr-surface px-2 text-right text-[13px] tabular-nums focus:border-cr-blue focus:outline-none';

  protected readonly runs = signal<PayRun[] | null>(null);
  protected readonly run = signal<PayRun | null>(null);
  protected readonly crewLoans = computed(() => (this.visibleRun()?.lines ?? []).flatMap(line =>
    line.crew_loan ? [{ id: line.id, name: line.name, loan: line.crew_loan }] : []));
  protected readonly pendingTerms = computed(() => this.crewLoans().some(row => row.loan.request_status === 'pending'));

  protected async requestTerms(run: PayRun, line: string, name: string): Promise<void> {
    if (this.busy() || !run.can_edit || !this.identity.has('payroll.manage')) return;
    if (await this.confirm.ask({
      title: 'Send to Loans?',
      body: `Include unpaid Mart charges for ${name} through today. Payroll approval will wait for repayment terms.`,
      confirmLabel: 'Send to Loans', icon: 'badge',
    })) {
      this.act(this.payroll.requestCrewTerms(run.id, line), 'Sent to Loans for repayment terms.');
    }
  }
  protected readonly error = signal<string | null>(null);
  protected readonly loadingRun = signal(false);
  protected readonly runError = signal<{ id: string; employeeId: string | null; message: string } | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly busy = signal(false);
  protected readonly savingPdf = signal(false);
  protected readonly pdfError = signal<string | null>(null);

  protected readonly view = signal<View>('simple');
  protected readonly showZeroBasicPay = signal(!this.isCrew());
  protected readonly crewRunRole = signal('all');

  protected readonly opened = signal<ReadonlySet<string>>(new Set<string>());

  protected readonly payslip = signal<PayRunLine | null>(null);
  protected readonly tripRecord = signal<PayRunLine | null>(null);

  protected readonly month = signal<string>('');
  protected readonly periods = signal<PayPeriodOption[]>([]);
  protected readonly loadingPeriods = signal(false);
  protected readonly periodsError = signal(false);

  protected readonly calendar = signal<PayrollCalendar | null>(null);

  protected readonly cutoffHint = computed(
    () => this.calendar()?.description ?? 'Payroll is cut off on the days your firm has set.',
  );
  protected readonly periodIndex = signal<number>(-1);

  protected readonly payDate = signal<string>('');

  protected readonly period = computed(
    () => this.periods().find((option) => option.index === this.periodIndex()) ?? null,
  );

  protected readonly cutoffRun = computed(() => {
    const period = this.period();
    if (period === null) return undefined;
    return this.runs()?.find((run) => run.period_start === period.start && run.period_end === period.end);
  });

  protected readonly officeCutoffs = computed(() => {
    const runs = this.runs() ?? [];
    const periods = this.periods();

    const cutoffs = periods.map((period) => {
      const run = runs.find((item) => item.period_start === period.start && item.period_end === period.end);
      const overlap = !run && runs.some((item) => item.period_start <= period.end && item.period_end >= period.start);
      return { ...period, index: period.index as number | null, run, overlap };
    });

    const historical = runs
      .filter((run) => run.period_end.startsWith(this.month()) &&
        !periods.some((period) => period.start === run.period_start && period.end === run.period_end))
      .map((run) => ({
        start: run.period_start, end: run.period_end, label: run.period_label,
        release: run.pay_date, index: null, run, overlap: false,
      }));

    return [...cutoffs, ...historical].sort((a, b) => a.start.localeCompare(b.start));
  });

  protected readonly visibleCrewRuns = computed(() => {
    const runs = this.runs();
    const period = this.period();
    if (!this.filterRunsByCutoff()) return runs;
    if (runs === null || period === null) return null;
    return runs.filter((run) => run.period_start === period.start && run.period_end === period.end);
  });

  protected readonly visibleRun = computed(() => {
    const run = this.run();
    if (!this.isCrew() || run === null || !this.filterRunsByCutoff()) return run;
    return this.visibleCrewRuns()?.some((candidate) => candidate.id === run.id) ? run : null;
  });

  private readonly remainingMartBalances = computed(() => {
    const run = this.visibleRun();
    if (!run?.can_edit || this.showSalaryRecords() || this.showRunHistory()) return null;
    const lines = this.linesWithSelectedPay().filter(line =>
      (line.store_outstanding_cents ?? 0) > line.store_deduction_cents && !line.crew_loan?.issued_at_setup);
    return lines.length ? { run, lines } : null;
  });

  private readonly linesWithSelectedPay = computed(() => {
    const lines = this.visibleRun()?.lines ?? [];
    return this.showZeroBasicPay() ? lines : lines.filter((line) => line.basic_cents !== 0);
  });

  protected readonly crewRunRoleFilters = computed(() => {
    const lines = this.linesWithSelectedPay();
    return [
      { value: 'all', label: 'All crew', count: lines.length },
      { value: 'driver', label: 'Drivers', count: lines.filter((line) => this.crewRoleOf(line) === 'driver').length },
      { value: 'helper', label: 'Helpers', count: lines.filter((line) => this.crewRoleOf(line) === 'helper').length },
    ];
  });

  protected readonly displayedLines = computed(() => {
    const lines = this.linesWithSelectedPay();
    const role = this.crewRunRole();
    return this.visibleRun()?.scope === 'crew' && role !== 'all'
      ? lines.filter((line) => this.crewRoleOf(line) === role)
      : lines;
  });

  protected readonly hasZeroBasicPay = computed(() =>
    this.visibleRun()?.lines.some((line) => line.basic_cents === 0) ?? false,
  );

  private crewRoleOf(line: PayRunLine): string | undefined {
    return line.crew_role ?? line.position?.trim().toLowerCase();
  }

  protected readonly deductionLine = signal<PayRunLine | null>(null);
  protected readonly deductionError = signal<string | null>(null);

  protected reviewDeductions(line: PayRunLine): void {
    this.deductionError.set(null);
    this.deductionLine.set(line);
  }

  protected saveDeductions(run: PayRun, line: PayRunLine, plan: DeductionPlan | null): void {
    if (this.busy() || !run.can_edit || !this.identity.has('payroll.manage')) return;
    this.busy.set(true);
    this.deductionError.set(null);
    this.payroll.adjustLine(run.id, line.id, { deduction_plan: plan }).subscribe({
      next: fresh => {
        this.busy.set(false);
        this.deductionLine.set(null);
        this.run.set(fresh);
        this.notice.set('Deductions updated for ' + line.name + '.');
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.deductionError.set(failure.error?.message ?? 'Could not save these deductions.');
      },
    });
  }

  protected debtAmount(line: PayRunLine, kind: DebtKind): number {
    return (line.components ?? []).reduce((total, item) =>
      total + (item.debt_kind === kind ? item.amount_cents : 0), 0);
  }

  protected readonly advancesTotal = computed(() => this.visibleRun()?.lines
    .reduce((sum, line) => sum + this.debtAmount(line, 'cash_advance'), 0) ?? 0);
  protected readonly loansTotal = computed(() => this.visibleRun()?.lines
    .reduce((sum, line) => sum + this.debtAmount(line, 'loan'), 0) ?? 0);

  protected readonly martUtangTotal = computed(() =>
    this.visibleRun()?.lines.reduce((total, line) => total + (line.store_deduction_cents ?? 0), 0) ?? 0,
  );

  protected readonly crewRunColumns: Column<PayRun>[] = [
    { label: 'Run number', kind: 'strong', value: (run) => run.reference },
    { label: 'Cutoff', value: (run) => run.period_label },
    { label: 'Pay date', value: (run) => fmt.date(run.pay_date), date: (run) => run.pay_date },
    { label: 'Crew', kind: 'num', value: (run) => run.staff_count },
    { label: 'Gross pay', kind: 'num', value: (run) => fmt.pesos(run.gross_cents, run.currency) },
    { label: 'Deductions', kind: 'num', value: (run) => fmt.pesos(run.deductions_cents, run.currency) },
    { label: 'Take-home pay', kind: 'num', value: (run) => fmt.pesos(run.net_cents, run.currency) },
    { label: 'Status', pill: (run) => ({ label: this.stateLabel(run), on: run.status !== 'draft' }) },
  ];

  protected readonly steps = computed(() => {
    const run = this.run();

    if (run === null) return [];

    const status = run.status;

    return [
      {
        n: 1,
        title: 'Check the figures',
        detail:
          'Every amount below was worked out from the employee records and the government rate tables. ' +
          'Anything that is wrong can be typed over while the run is a draft.',
        state: status === 'draft' ? 'now' : 'done',
      },
      {
        n: 2,
        title: 'Approve',
        detail:
          'Locks the run so payslips can go out. After this nothing on it can be changed — ' +
          'a correction means a new run or a journal entry.',
        state: status === 'draft' ? 'later' : 'done',
      },
      {
        n: 3,
        title: 'Pay and record',
        detail:
          'Say the money has gone out. This is what writes the run into the accounts: ' +
          'wages to expense, each fund to what it is owed, the take-home out of the bank.',
        state: status === 'paid' ? 'done' : status === 'approved' ? 'now' : 'later',
      },
    ];
  });

  protected readonly nextStep = computed(() => {
    const run = this.run();

    if (run === null) return null;

    if (run.status === 'draft') {
      return run.staff_count === 0
        ? `Nobody is on this run. ${this.nobodyCopy()} Check the roster, then rebuild.`
        : 'Check the payslips below. When they are right, approve the run.';
    }

    if (run.status === 'approved') {
      return `Approved and locked. Hand out the payslips, then record the run as paid once ${fmt.pesos(run.net_cents)} has left the bank.`;
    }

    return run.journal_reference === null
      ? 'Paid. This run is finished.'
      : `Paid, and in the accounts as ${run.journal_reference}. This run is finished.`;
  });

  protected readonly schedules = [
    { value: 'split', label: 'Split across every run' },
    { value: 'first', label: 'All on the first run' },
    { value: 'second', label: 'All on the second run' },
  ] as const;

  protected readonly canSetPolicy = computed(() => this.identity.has('company.manage'));

  protected readonly missingContributions = computed(() => {
    const run = this.run();

    if (run === null || !(run.can_edit || run.can_approve)) return null;

    const people = run.lines
      .map((line) => ({
        name: line.name,
        missing: [
          line.sss_enrolled === false ? 'SSS' : null,
          line.philhealth_enrolled === false ? 'PhilHealth' : null,
          line.pagibig_enrolled === false ? 'Pag-IBIG' : null,
        ].filter((agency): agency is string => agency !== null),
      }))
      .filter((person) => person.missing.length > 0);

    if (people.length === 0) return null;

    return {
      people,
      everybody: people.length === run.lines.length && people.every((p) => p.missing.length === 3),
    };
  });

  constructor() {
    effect(() => {
      const remaining = this.remainingMartBalances();
      untracked(() => {
        this.alerts.dismissWarning();
        if (!remaining || !this.alerts.visibleIn() || this.alerts.message()) return;
        const { run, lines } = remaining;
        if (lines.length === 1) {
          this.explainMart(run, lines[0]);
        } else {
          this.alerts.warn(`${lines.length} employees have remaining Mart balances`,
            'Select the deduction details beside a balance to review how much this payroll covers.');
        }
      });
    });

    effect(() => {
      this.scope();
      this.clearRunRequest();
      this.run.set(null);
      this.officeDraftOpen.set(false);
      this.payslip.set(null);
      this.notice.set(null);
      untracked(() => this.load());
    });

    const month = this.route.snapshot.queryParamMap.get('month');
    this.loadPeriods(month && /^\d{4}-(0[1-9]|1[0-2])$/.test(month) ? month : undefined, undefined, this.linkedCutoff);

    this.components.list(true).subscribe({
      next: (res) => this.catalogue.set(res.data.filter((row) => row.kind === 'deduction')),
      error: () => undefined,
    });
  }

  protected loadPeriods(month?: string, edge?: 'first' | 'last', cutoff?: string | null): void {
    const request = ++this.periodRequest;
    this.loadingPeriods.set(true);
    this.periodsError.set(false);
    const periods = this.isCrew() ? this.payroll.periods(month) : this.payroll.periods(month, 'office');
    periods.subscribe({
      next: (page) => {
        if (request !== this.periodRequest) return;
        this.periods.set(page.data);
        this.month.set(String(page.meta?.['month'] ?? month ?? ''));
        this.calendar.set((page.meta?.['calendar'] as PayrollCalendar | undefined) ?? null);

        const keep = page.data.find((option) => option.index === this.periodIndex());
        const boundary = edge === 'first' ? page.data[0] : edge === 'last' ? page.data.at(-1) : undefined;
        const linked = page.data.find((option) => option.start === cutoff);
        const chosen = linked ?? boundary ?? keep ?? page.data.find((option) => option.suggested) ?? page.data[0];

        if (chosen !== undefined) this.choosePeriod(chosen.index);
        this.loadingPeriods.set(false);
      },
      error: () => {
        if (request !== this.periodRequest) return;
        this.loadingPeriods.set(false);
        this.periodsError.set(true);
      },
    });
  }

  protected moveCutoff(direction: -1 | 1): void {
    const periods = this.periods();
    const position = periods.findIndex((option) => option.index === this.periodIndex());
    if (position < 0 || this.loadingPeriods()) return;
    this.clearRunRequest();
    this.filterRunsByCutoff.set(true);

    const adjacent = periods[position + direction];
    if (adjacent) {
      this.choosePeriod(adjacent.index);
      return;
    }

    const month = new Date(`${this.month()}-01T00:00:00Z`);
    month.setUTCMonth(month.getUTCMonth() + direction);
    this.loadPeriods(month.toISOString().slice(0, 7), direction === -1 ? 'last' : 'first');
  }

  protected setSchedule(schedule: string): void {
    const run = this.run();

    this.busy.set(true);

    this.company.updateProfile({ payroll_deduct_on: schedule }).subscribe({
      next: (company) => {
        this.busy.set(false);
        this.notice.set(company.payroll_deduct_on_detail);

        if (run !== null && run.can_edit)
          this.act(this.payroll.rebuild(run.id), company.payroll_deduct_on_detail);
        else if (run !== null) this.choose(run.id);
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.notice.set(
          failure.status === 403
            ? 'Changing when the contributions come off is a company setting, and this account cannot change company settings.'
            : (failure.error?.message ?? 'Could not change that setting.'),
        );
      },
    });
  }

  protected choosePeriod(index: number): void {
    this.periodIndex.set(index);

    const period = this.periods().find((option) => option.index === index);

    if (period !== undefined) {
      this.payDate.set(period.release);
      if (this.isCrew() && this.crewView() === 'runs' && this.filterRunsByCutoff()
        && this.runs() !== null && !this.loadingRun() && !this.runError()) {
        this.openCutoffRun();
      }
    }
  }

  protected openOfficeDraft(index: number): void {
    if (!this.canManagePayroll()) return;
    this.choosePeriod(index);
    this.officeDraftError.set('');
    this.officeDraftOpen.set(true);
  }

  protected closeOfficeCutoff(): void {
    this.clearRunRequest();
    this.officeDraftOpen.set(false);
    this.run.set(null);
    this.payslip.set(null);
    this.notice.set(null);
    this.pdfError.set(null);
  }

  protected browseOfficeMonth(month: string): void {
    if (month) this.loadPeriods(month);
  }

  protected moveOfficeMonth(offset: -1 | 1): void {
    if (!this.month() || this.loadingPeriods()) return;
    const month = new Date(`${this.month()}-01T00:00:00Z`);
    month.setUTCMonth(month.getUTCMonth() + offset);
    this.browseOfficeMonth(month.toISOString().slice(0, 7));
  }

  protected openCutoffRun(): void {
    this.clearRunRequest();
    this.filterRunsByCutoff.set(true);
    this.crewView.set('runs');
    const run = this.cutoffRun();
    this.payslip.set(null);
    if (run?.id !== this.run()?.id) this.run.set(null);
    if (run && !this.run()) this.choose(run.id);
  }

  protected openRunHistory(): void {
    this.clearRunRequest();
    this.crewView.set('history');
  }

  protected openSalaryRecords(): void {
    this.clearRunRequest();
    this.crewView.set('salaries');
  }

  private clearRunRequest(): void {
    this.runRequest++;
    this.loadingRun.set(false);
    this.runError.set(null);
  }

  protected openHistoryRun(id: string): void {
    this.crewView.set('runs');
    if (id !== this.run()?.id) this.run.set(null);
    this.choose(id);
  }

  protected selectCrewCutoff(value: string): void {
    this.clearRunRequest();
    if (value === 'all') {
      this.filterRunsByCutoff.set(false);
      return;
    }
    this.filterRunsByCutoff.set(true);
    this.choosePeriod(Number(value));
  }

  protected browseCrewMonth(month: string): void {
    if (month) {
      this.clearRunRequest();
      this.filterRunsByCutoff.set(true);
      this.loadPeriods(month);
    }
  }

  protected load(): void {
    const scope = this.scope();

    allPages((page) => this.payroll.list({ ...page, scope })).subscribe({
      next: (runs) => {
        if (scope !== this.scope()) return;

        this.runs.set(runs);
        this.error.set(null);

        const current = this.run();
        const first = this.filterRunsByCutoff() ? this.cutoffRun() : runs[0];

        if (this.linkedRunId !== null) {
          const id = this.linkedRunId;
          this.choose(id, scope === 'crew' ? this.route.snapshot.queryParamMap.get('employee') : null);
        } else if (current === null && first !== undefined && scope === 'crew' && this.crewView() === 'runs'
          && !this.loadingRun() && this.runError() === null) this.choose(first.id);
        else if (current !== null) {
          const fresh = runs.find((candidate) => candidate.id === current.id);

          if (fresh === undefined) this.run.set(null);
        }
      },
      error: () => {
        if (scope !== this.scope()) return;
        this.runs.set(null);
        this.error.set('Could not load the pay runs. Check the connection and try again.');
      },
    });
  }

  protected choose(id: string, employeeId: string | null = null): void {
    const request = ++this.runRequest;
    const scope = this.scope();
    if (this.linkedRunId === id) this.linkedRunId = null;
    this.deductionLine.set(null);
    this.loadingRun.set(true);
    this.runError.set(null);
    this.payslip.set(null);
    this.opened.set(new Set<string>());

    this.payroll.find(id).subscribe({
      next: (run) => {
        if (request !== this.runRequest || scope !== this.scope()) return;
        this.loadingRun.set(false);
        if (!this.isCrew() && run.period_end.slice(0, 7) !== this.month()) {
          this.loadPeriods(run.period_end.slice(0, 7), undefined, run.period_start);
        }
        this.run.set(run);
        this.error.set(null);
        if (employeeId !== null) {
          const line = run.lines.find((candidate) => candidate.employee_id === employeeId);
          if (line) this.payslip.set(line);
          else this.alerts.show('This crew member has no payslip on that run.');
        }
      },
      error: (failure: HttpErrorResponse) => {
        if (request !== this.runRequest || scope !== this.scope()) return;
        this.loadingRun.set(false);
        if (failure.status === 404 || failure.status === 410) {
          this.runs.update((runs) => runs?.filter((run) => run.id !== id) ?? null);
          this.run.set(null);
          this.notice.set('This payroll run is no longer available. Choose another run.');
          if (scope === 'crew') {
            this.filterRunsByCutoff.set(false);
            this.openRunHistory();
          }
          return;
        }
        this.runError.set({ id, employeeId, message: failure.status === 403
          ? 'Your account does not have access to this payroll run.'
          : 'Could not load this payroll run. Try loading it again.' });
      },
    });
  }

  protected toggle(id: string): void {
    const next = new Set(this.opened());

    if (next.has(id)) next.delete(id);
    else next.add(id);

    this.opened.set(next);
  }

  protected isOpen(id: string): boolean {
    return this.opened().has(id);
  }

  protected earnings(run: PayRun, line: PayRunLine): Part[] {
    const basic: Part =
      line.pay_basis === 'per_trip'
        ? {
            label: `Trip pay for ${run.period_label}`,
            why: `${line.trips} ${line.trips === 1 ? 'haul' : 'hauls'} counted for pay. Each uses the salary recorded on the trip or the applicable contract rate.`,
            cents: line.basic_cents,
            field: null,
          }
        : line.pay_basis === 'daily'
          ? {
              label: `Daily pay for ${run.period_label}`,
              why: `${line.days_worked} ${line.days_worked === 1 ? 'day' : 'days'} on the truck sheet, times the daily rate on their contract.`,
              cents: line.basic_cents,
              field: null,
            }
          : {
              label: `Basic pay for ${run.period_label}`,
              why: 'This cutoff’s share of the monthly salary under the company’s payroll calendar.',
              cents: line.basic_cents,
              field: null,
            };

    const parts: Part[] = [
      basic,
      {
        label: 'Allowance',
        why: 'Meal, transport or any other allowance for this period.',
        cents: line.allowance_cents,
        field: 'allowance_cents',
      },
      {
        label: 'Overtime',
        why: 'Overtime worked in this period, entered by the office.',
        cents: line.overtime_cents,
        field: 'overtime_cents',
      },
      {
        label: 'Adjustment',
        why: 'A bonus, or a deduction for time not worked. May be a minus figure.',
        cents: line.adjustments_cents,
        field: 'adjustments_cents',
        signed: true,
      },
    ];

    return run.can_edit ? parts : parts.filter((part) => part.cents !== 0 || part.field === null);
  }

  protected deductions(run: PayRun, line: PayRunLine): Part[] {
    const share = run.carries_contributions
      ? run.deduct_on === 'split'
        ? 'This cutoff’s share of the monthly contribution under the company’s schedule.'
        : `The whole month's contribution: this firm takes it all on the ${run.is_first_cutoff ? 'first' : 'second'} cutoff.`
      : `Nothing on this payslip — this firm takes the whole month on the ${run.is_first_cutoff ? 'second' : 'first'} cutoff.`;

    const notEnrolled = (agency: string) =>
      `Not deducted — this person is not enrolled with ${agency}. Change that on the Benefits page.`;

    const parts: Part[] = [
      {
        label: 'SSS',
        why:
          line.sss_enrolled === false
            ? notEnrolled('SSS')
            : `Social Security — retirement, sickness and maternity cover. A share of the monthly salary up to a ceiling. ${share}`,
        cents: line.sss_cents,
        field: 'sss_cents',
      },
      {
        label: 'PhilHealth',
        why:
          line.philhealth_enrolled === false
            ? notEnrolled('PhilHealth')
            : `Government health insurance. A share of the monthly salary between a floor and a ceiling. ${share}`,
        cents: line.philhealth_cents,
        field: 'philhealth_cents',
      },
      {
        label: 'Pag-IBIG',
        why:
          line.pagibig_enrolled === false
            ? notEnrolled('Pag-IBIG')
            : `The housing fund. A share of the monthly salary, capped — so most payslips show the cap rather than the percentage. ${share}`,
        cents: line.pagibig_cents,
        field: 'pagibig_cents',
      },
      {
        label: 'Withholding tax',
        why: 'Income tax withheld for the employee.',
        cents: line.withholding_tax_cents,
        field: 'withholding_tax_cents',
      },
      {
        label: 'Mart Utang',
        why: this.martUtangExplanation(run, line),
        cents: line.store_deduction_cents,
        field: null,
      },
      {
        label: 'Other deduction',
        why: 'Use this for one-off deductions. Review Mart, cash advances and loan payments separately.',
        cents: line.other_deductions_cents,
        field: 'other_deductions_cents',
      },
    ];

    return parts.filter((part) => {
      if (part.field === null) return part.cents !== 0 || (line.store_carry_forward_cents ?? 0) > 0
        || (line.mart_transferred_cents ?? 0) > 0
        || (run.can_edit && (line.store_outstanding_cents ?? 0) > 0);
      if (part.field === 'withholding_tax_cents') return !!line.withholding_tax_enabled || part.cents > 0;

      return part.field !== 'other_deductions_cents' || part.cents !== 0 || run.can_edit;
    });
  }

  protected explainMart(run: PayRun, line: PayRunLine): void {
    this.alerts.warn(`${line.name} · ${fmt.pesos(line.store_deduction_cents)} Mart deduction`, this.martUtangExplanation(run, line));
  }

  private martUtangExplanation(run: PayRun, line: PayRunLine): string {
    if (line.deduction_options?.manual) return 'Manually selected for this cutoff. Any unpaid balance stays on the Mart account.';
    if (line.mart_transferred_cents) return `${fmt.pesos(line.mart_transferred_cents)} transferred to a loan.`;
    if (line.debt_limit_exceeded) return 'Review the loan and cash advance deductions before approval. They already exceed 50% of take-home pay before debt deductions.';
    if (line.mart_pending_transfer_cents) return `${fmt.pesos(line.mart_pending_transfer_cents)} will transfer to a loan on approval. Repayments start next cutoff.`;
    if (run.mart_conversion_enabled) return 'The combined loan, cash advance, and Mart Utang deduction is limited to 50% of take-home pay before these deductions.';
    const cap = 'Mart, loan and advance deductions share a 50% limit.';
    const carry = line.store_carry_forward_cents ?? 0;
    if (run.can_edit && line.store_reserved_cents && !line.store_available_cents) {
      return `${fmt.pesos(line.store_reserved_cents)} is reserved on another payroll draft.`;
    }
    if (run.can_edit && line.store_available_cents === 0 && line.store_outstanding_cents && !line.store_deduction_cents) {
      return 'No Mart charges are due yet. Future-dated charges become eligible on their charge date.';
    }
    if (run.can_edit && !line.store_deduction_cents && line.net_cents <= 0) {
      return `No pay is available for this deduction. ${cap}`;
    }
    if (carry > 0) return `${cap} ${fmt.pesos(carry)} remains for later payrolls.`;
    if (run.can_edit && !line.store_deduction_cents) return `${cap} Refresh Mart Utang to check the latest balance.`;

    return cap;
  }

  protected build(): void {
    const period = this.period();

    if (this.busy() || period === null || this.cutoffRun() || !this.payDate()) return;

    const office = !this.isCrew();
    if (office && !this.canManagePayroll()) return;
    this.officeDraftError.set('');
    this.busy.set(true);

    this.payroll
      .create({
        scope: this.scope(),
        period_start: period.start,
        period_end: period.end,
        pay_date: this.payDate(),
      })
      .subscribe({
        next: (run) => {
          this.busy.set(false);
          this.officeDraftOpen.set(false);
          this.payslip.set(null);
          this.run.set(run);
          this.notice.set(
            run.staff_count === 0
              ? `${run.reference} opened, with nobody on it. ${this.nobodyCopy()}`
              : `${run.reference} built · ${run.staff_count} on the ${this.isCrew() ? 'crew' : 'office'} payroll · take-home ${fmt.pesos(run.net_cents)}.`,
          );
          this.load();
        },
        error: (failure: HttpErrorResponse) => {
          this.busy.set(false);
          const message = failure.error?.errors?.pay_date?.[0] ?? failure.error?.errors?.period_start?.[0]
            ?? failure.error?.message ?? 'Could not create the payroll draft. Try again.';
          if (office) this.officeDraftError.set(message);
          else this.notice.set(message);
        },
      });
  }

  protected async rebuild(run: PayRun): Promise<void> {
    const go = await this.confirm.ask({
      title: `Work ${run.reference} out again?`,
      body:
        'Every payslip is thrown away and worked out again from the employee records and the rate ' +
        'tables as they now stand. Any allowance, overtime or advance typed in by hand is lost with them.',
      confirmLabel: 'Work it out again',
      icon: 'gauge',
    });

    if (!go) return;

    this.act(this.payroll.rebuild(run.id), `${run.reference} worked out again.`);
  }

  protected refreshMartUtang(run: PayRun): void {
    if (this.busy() || !run.can_edit || !this.identity.has('payroll.manage')) return;
    this.act(this.payroll.refreshStoreDeductions(run.id), `Mart Utang deductions refreshed for ${run.reference}.`);
  }

  protected async approve(run: PayRun): Promise<void> {
    const loans = this.crewLoans().filter(entry => !entry.loan.issued_at_setup);
    const repayment = loans.reduce((sum, entry) => sum + entry.loan.total_cents, 0);
    const interest = loans.reduce((sum, entry) => sum + entry.loan.interest_cents, 0);
    const go = await this.confirm.ask({
      title: `Approve ${run.reference}?`,
      body:
        `${run.staff_count} ${run.staff_count === 1 ? 'payslip' : 'payslips'}, ` +
        `${fmt.pesos(run.net_cents)} of take-home pay. ` +
        (loans.length ? `Approval creates ${loans.length} crew loan(s) with ${fmt.pesos(repayment)} due including ${fmt.pesos(interest)} interest. ` : '') +
        'Approving locks the run so payslips can go out, and nothing on it can be changed afterwards.',
      confirmLabel: 'Approve run',
      icon: 'badge',
    });

    if (!go) return;

    this.act(this.payroll.approve(run.id, run.net_cents), `${run.reference} approved and locked.`);
  }

  protected readonly paying = signal<PayRun | null>(null);

  protected payrollSettled(run: PayRun): void {
    this.paying.set(null);
    this.run.set(run);
    this.notice.set(`${run.reference} paid. ${fmt.pesos(run.net_cents)} recorded in Cash Flow.`);
    this.load();
  }

  protected async remove(run: PayRun): Promise<void> {
    const go = await this.confirm.ask({
      title: `Delete ${run.reference}?`,
      body: 'A draft has never been approved and no payslip has gone out, so deleting it pays nobody differently.',
      confirmLabel: 'Delete draft',
      danger: true,
    });

    if (!go) return;

    this.busy.set(true);

    this.payroll.remove(run.id).subscribe({
      next: () => {
        this.busy.set(false);
        this.notice.set(`${run.reference} deleted.`);
        this.run.set(null);
        this.load();
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.notice.set(failure.error?.message ?? 'Could not delete that run.');
      },
    });
  }

  protected toggleWithholding(run: PayRun, line: PayRunLine, event: Event): void {
    const input = event.target as HTMLInputElement;
    const enabled = input.checked;
    this.busy.set(true);
    this.payroll.adjustLine(run.id, line.id, { withholding_tax_enabled: enabled }).subscribe({
      next: (fresh) => {
        this.busy.set(false);
        this.run.set(fresh);
        this.notice.set(null);
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        input.checked = !!line.withholding_tax_enabled;
        this.notice.set(failure.error?.message ?? 'Could not change withholding tax for this employee.');
      },
    });
  }

  protected edit(
    run: PayRun,
    line: PayRunLine,
    field: keyof PayRunLinePayload | null,
    value: string,
  ): void {
    if (field === null) return;

    const pesos = Number(value);

    if (!Number.isFinite(pesos)) return;

    this.busy.set(true);

    this.payroll.adjustLine(run.id, line.id, { [field]: Math.round(pesos * 100) }).subscribe({
      next: (fresh) => {
        this.busy.set(false);
        this.run.set(fresh);
        this.notice.set(null);
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.notice.set(failure.error?.message ?? 'Could not save that correction.');
      },
    });
  }

  protected note(
    run: PayRun,
    line: PayRunLine,
    field: 'adjustment_note' | 'deduction_note',
    value: string,
  ): void {
    this.payroll.adjustLine(run.id, line.id, { [field]: value === '' ? null : value }).subscribe({
      next: (fresh) => this.run.set(fresh),
      error: (failure: HttpErrorResponse) =>
        this.notice.set(failure.error?.message ?? 'Could not save that note.'),
    });
  }

  protected readonly catalogue = signal<PayComponent[]>([]);

  protected readonly draft = signal<Record<string, { name: string; amount: string }>>({});

  protected draftFor(lineId: string): { name: string; amount: string } {
    return this.draft()[lineId] ?? { name: '', amount: '' };
  }

  protected setDraft(lineId: string, field: 'name' | 'amount', value: string): void {
    this.draft.update((all) => ({
      ...all,
      [lineId]: { ...this.draftFor(lineId), [field]: value },
    }));
  }

  protected addDeduction(run: PayRun, line: PayRunLine): void {
    const draft = this.draftFor(line.id);
    const name = draft.name.trim();
    const pesos = Number(draft.amount);

    if (name === '' || !Number.isFinite(pesos) || pesos <= 0) {
      this.alerts.show('Give the deduction a name and an amount.');

      return;
    }

    const known = this.catalogue().find(
      (component) => component.name.toLowerCase() === name.toLowerCase(),
    );

    this.busy.set(true);

    this.payroll
      .addDeduction(run.id, line.id, {
        pay_component_id: known?.id ?? null,
        name,
        amount_cents: Math.round(pesos * 100),
      })
      .subscribe({
        next: (fresh) => {
          this.busy.set(false);
          this.run.set(fresh);
          this.notice.set(null);
          this.draft.update((all) => ({ ...all, [line.id]: { name: '', amount: '' } }));
        },
        error: (failure: HttpErrorResponse) => {
          this.busy.set(false);
          this.notice.set(failure.error?.message ?? 'Could not add that deduction.');
        },
      });
  }

  protected removeDeduction(run: PayRun, line: PayRunLine, componentId: string): void {
    this.busy.set(true);

    this.payroll.removeDeduction(run.id, line.id, componentId).subscribe({
      next: (fresh) => {
        this.busy.set(false);
        this.run.set(fresh);
        this.notice.set(null);
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.notice.set(failure.error?.message ?? 'Could not remove that deduction.');
      },
    });
  }

  protected charges(line: PayRunLine): PayslipComponent[] {
    return line.components.filter((component) => component.kind === 'deduction');
  }

  protected trips(line: PayRunLine): PayslipTrip[] {
    return line.trip_details ?? [];
  }

  protected seatLabel(trip: PayslipTrip): string {
    return trip.seat === 'driver' ? 'Drove' : 'Helper';
  }

  protected print(): void {
    this.savePdf('print');
  }

  protected savePdf(mode: FileDelivery = 'save'): void {
    const run = this.visibleRun();
    if (run === null) return;

    const slip = this.payslip();

    this.savingPdf.set(true);
    this.pdfError.set(null);

    const role = !slip && run.scope === 'crew' ? this.crewRunRole() : undefined;
    if (role && !this.displayedLines().some(line => line.basic_cents > 0)) {
      this.savingPdf.set(false);
      this.pdfError.set('No employees with positive basic pay in this group.');
      return;
    }
    this.payroll.pdf(run.id, slip?.id, role).subscribe({
      next: (blob) => {
        const name = slip
          ? `payslip-${run.reference}-${slip.name.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.pdf`
          : `payroll-${run.reference}${role ? '-' + role : ''}.pdf`;

        deliverFile(mode, blob, name);
        this.savingPdf.set(false);
      },
      error: () => {
        this.savingPdf.set(false);
        this.pdfError.set('Could not prepare the PDF. Check the connection and try again.');
      },
    });
  }

  protected pesos(cents: number): string {
    return (cents / 100).toFixed(2);
  }

  protected stateLabel(run: PayRun): string {
    if (run.status === 'paid') return 'Paid';
    if (run.status === 'approved') return 'Approved · not yet paid';

    return 'Draft';
  }

  protected stateClass(run: PayRun): string {
    if (run.status === 'paid') return 'bg-cr-success-bg text-cr-success';
    if (run.status === 'approved') return 'bg-cr-tint text-cr-blue';

    return 'bg-cr-warning-bg text-cr-warning';
  }

  private act(request: ReturnType<PayrollService['approve']>, message: string): void {
    this.busy.set(true);

    request.subscribe({
      next: (run) => {
        this.busy.set(false);
        this.run.set(run);
        this.notice.set(message);
        this.load();
      },
      error: (failure: HttpErrorResponse) => {
        this.busy.set(false);
        this.notice.set(failure.error?.message ?? 'That did not go through.');
      },
    });
  }
}
