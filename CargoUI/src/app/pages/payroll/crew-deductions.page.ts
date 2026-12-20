import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule, NgForm } from '@angular/forms';
import { ActivatedRoute } from '@angular/router';
import { catchError, map, of, startWith, switchMap } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CrewCutoffDeduction, PayPeriodOption } from '../../models/hr/payroll.model';
import { CrewPayReportService } from '../../services/hr/crew-pay-report.service';
import { CashAdvanceEmployee, PayrollLoanRequest, PayrollService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { cutoffRange } from '../../shared/billing-cutoff';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { ErrorState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-crew-deductions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, ErrorState, FormsModule, SkeletonRows],
  templateUrl: './crew-deductions.page.html',
  styles: `
    @supports (appearance: base-select) {
      .cash-advance-picker,
      .cash-advance-picker::picker(select) {
        appearance: base-select;
      }

      .cash-advance-picker {
        display: flex;
        align-items: center;
      }

      .cash-advance-picker::picker(select) {
        max-height: 18rem;
        overflow: auto;
        border: 1px solid var(--color-cr-line);
        border-radius: var(--radius-control);
        background: var(--color-cr-surface);
      }

      .cash-advance-picker option {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        padding: 0.5rem 0.75rem;
      }

      .cash-advance-picker option:checked,
      .cash-advance-picker option:is(:hover, :focus-visible) {
        background: var(--color-cr-tint);
      }

      .cash-advance-picker option::checkmark,
      .cash-advance-picker .employee-option-separator {
        display: none;
      }

      .cash-advance-picker .employee-option-name {
        min-width: 0;
        overflow-wrap: anywhere;
      }

      .cash-advance-picker .employee-option-position {
        max-width: 45%;
        margin-inline-start: auto;
        text-align: end;
        overflow-wrap: anywhere;
        color: var(--color-cr-blue);
      }
    }
  `,
})
export class CrewDeductionsPage {
  private readonly route = inject(ActivatedRoute);
  private readonly reports = inject(CrewPayReportService);
  private readonly payroll = inject(PayrollService);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);

  protected readonly kind = this.route.snapshot.data['kind'] === 'loan' ? 'loan' : 'cash_advance';
  protected readonly isCashAdvance = this.kind === 'cash_advance';
  protected readonly label = this.kind === 'loan' ? 'Loan' : 'Cash advance';
  protected readonly canManage = computed(() => this.identity.has('payroll.manage'));
  protected readonly cutoffRange = cutoffRange;
  protected readonly fmt = fmt;
  protected readonly control = 'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm';
  protected readonly month = signal('');
  protected readonly selectedStart = signal('');
  protected readonly employeeId = signal('');
  protected readonly amount = signal<number | null>(null);
  protected readonly loanTerm = signal<number | null>(1);
  private readonly settingsReload = signal(0);
  protected readonly settings = toSignal(toObservable(this.settingsReload).pipe(switchMap(() =>
    this.payroll.deductionSettings().pipe(
      map((items) => ({ items, failed: false })),
      catchError(() => of({ items: null, failed: true })),
      startWith({ items: null, failed: false }),
    ),
  )), { initialValue: { items: null, failed: false } });
  protected readonly maxAmountCents = computed(() => {
    const settings = this.settings().items;
    return this.isCashAdvance ? settings?.cash_advance_max_amount_cents : settings?.loan_max_amount_cents;
  });
  private readonly amountCents = computed(() => Math.round(Number(this.amount()) * 100));
  protected readonly installment = computed(() => {
    const settings = this.settings().items;
    const term = Number(this.loanTerm());
    const cents = this.amountCents();
    if (!settings || !Number.isInteger(term) || term < 1 || term > settings.loan_max_cutoffs ||
        !Number.isInteger(cents) || cents < term || cents > settings.loan_max_amount_cents) return null;

    const rate = settings.loan_rates.find((row) => row.term === term)?.rate_bp ?? 0;
    const base = Math.floor(cents / term);
    let balance = cents;
    const rows = Array.from({ length: term }, (_, index) => {
      const principal = base + Number(index < cents % term);
      const interest = Math.floor((balance * rate + 5_000) / 10_000);
      balance -= principal;
      return { number: index + 1, principal, interest, payment: principal + interest };
    });
    const interest = rows.reduce((sum, row) => sum + row.interest, 0);
    return { rate, rows, interest, total: cents + interest, min: rows[term - 1].payment, max: rows[0].payment };
  });
  protected readonly note = signal('');
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly success = signal('');
  private readonly periodReload = signal(0);
  private readonly rowReload = signal(0);
  protected readonly requests = toSignal(toObservable(this.rowReload).pipe(
    switchMap(() => this.isCashAdvance ? of([]) : this.payroll.loanRequests().pipe(catchError(() => of(null)))),
  ));
  protected readonly terms = signal<Record<string, number>>({});

  protected remaining(row: PayrollLoanRequest): number {
    return row.installments.reduce((sum, installment) => sum + installment.remaining_cents, 0);
  }

  protected outstanding(row: CrewCutoffDeduction): number {
    return Math.max(0, row.amount_cents - Number(row.committed_cents ?? 0) - (row.converted_cents ?? 0));
  }

  protected chooseTerm(id: string, term: number): void {
    this.terms.update(values => ({ ...values, [id]: term }));
  }

  protected interest(principal: number, term: number): number {
    return Math.round(principal * 3 * term / 100);
  }

  protected saveTerms(row: PayrollLoanRequest, term: number): void {
    if (this.saving() || !this.canManage()) return;
    this.saving.set(true);
    this.error.set('');
    this.success.set('');
    this.payroll.requestCrewTerms(row.run_id, row.id, { term, principal_cents: row.principal_cents })
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: () => {
          this.saving.set(false);
          this.success.set(`Loan issued for ${row.name}. The original balances were transferred to the loan.`);
          this.retryRecords();
        },
        error: response => {
          this.saving.set(false);
          this.error.set(response.error?.message ?? 'Could not save repayment terms.');
          this.retryRecords();
        },
      });
  }
  private readonly rosterReload = signal(0);

  protected readonly periods = toSignal(toObservable(computed(() => ({
    month: this.month(), reload: this.periodReload(),
  }))).pipe(switchMap(({ month }) => this.payroll.periods(month, 'crew').pipe(
    map((page) => ({ items: page.data, month: String(page.meta?.['month'] ?? month), failed: false })),
    catchError(() => of({ items: [] as PayPeriodOption[], month, failed: true })),
    startWith({ items: null, month, failed: false }),
  ))), { initialValue: { items: null, month: '', failed: false } });

  protected readonly period = computed<PayPeriodOption | null>(() => {
    const items = this.periods().items ?? [];
    return items.find((item) => item.start === this.selectedStart())
      ?? items.find((item) => item.suggested) ?? items.at(0) ?? null;
  });

  protected readonly roster = toSignal(toObservable(computed(() => ({
    canManage: this.canManage(), reload: this.rosterReload(),
  }))).pipe(switchMap(({ canManage }) => canManage ? (
    this.isCashAdvance ? this.payroll.cashAdvanceEmployees() : this.reports.roster()
  ).pipe(
    map((items) => ({ items, failed: false })),
    catchError(() => of({ items: [] as CashAdvanceEmployee[], failed: true })),
    startWith({ items: null, failed: false }),
  ) : of({ items: [] as CashAdvanceEmployee[], failed: false }))),
  { initialValue: { items: null, failed: false } });

  protected readonly records = toSignal(toObservable(computed(() => ({
    period: this.period(), reload: this.rowReload(),
  }))).pipe(switchMap(({ period }) => period ? (
    this.isCashAdvance
      ? this.payroll.cashAdvances(period.start, period.end)
      : this.payroll.loans(period.start, period.end)
  ).pipe(
    map((items) => ({ items: items.filter((item) => item.kind === this.kind), failed: false })),
    catchError(() => of({ items: [] as CrewCutoffDeduction[], failed: true })),
    startWith({ items: null, failed: false }),
  ) : of({ items: [] as CrewCutoffDeduction[], failed: false }))),
  { initialValue: { items: null, failed: false } });

  protected readonly total = computed(() =>
    this.records().items?.reduce((sum, entry) => sum + entry.amount_cents, 0) ?? 0,
  );

  protected chooseMonth(month: string): void {
    if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) return;
    this.selectedStart.set('');
    this.month.set(month);
    this.success.set('');
    this.error.set('');
  }

  protected choosePeriod(start: string): void {
    this.selectedStart.set(start);
    this.success.set('');
    this.error.set('');
  }

  protected retryPeriods(): void { this.periodReload.update((value) => value + 1); }
  protected retryRoster(): void { this.rosterReload.update((value) => value + 1); }
  protected retryRecords(): void { this.rowReload.update((value) => value + 1); }
  protected retrySettings(): void { this.settingsReload.update((value) => value + 1); }

  protected save(form: NgForm): void {
    const period = this.period();
    const employeeId = this.employeeId();
    const cents = this.amountCents();
    const max = this.maxAmountCents();
    const payment = this.installment();
    if (!this.canManage() || this.saving() || !period || !employeeId || max === undefined) return;
    if (!Number.isInteger(cents) || cents < 1 || cents > max) {
      this.error.set(`Enter an amount between ₱0.01 and ${fmt.pesos(max)}.`);
      return;
    }

    if (!this.isCashAdvance && !payment) {
      this.error.set('Enter a term within the configured limit and at least one cent of principal per cutoff.');
      return;
    }

    this.saving.set(true);
    this.error.set('');
    this.success.set('');
    const details = { from: period.start, to: period.end, amount_cents: cents, note: this.note().trim() || null };
    const request = this.isCashAdvance
      ? this.payroll.recordCashAdvance(employeeId, details)
      : this.reports.addDeduction(employeeId, { ...details, kind: this.kind, loan_term: this.loanTerm(), expected_rate_bp: payment?.rate });
    request.pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: () => {
        this.saving.set(false);
        form.resetForm({ employee: employeeId, amount: null, note: '', loanTerm: 1 });
        this.success.set(this.isCashAdvance ? 'Cash advance deduction recorded.' : 'Loan installments scheduled.');
        this.retryRecords();
      },
      error: (response) => {
        this.saving.set(false);
        this.error.set(response.error?.message ?? 'Could not record the deduction. Try again.');
        if (response.status === 409) this.retrySettings();
      },
    });
  }
}
