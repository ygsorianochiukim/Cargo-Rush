import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';

import { MoneyInput } from '../../shared/money-input';
import { PayrollDeductionSettings as Settings } from '../../models/hr/payroll.model';
import { PayrollService } from '../../services/hr/payroll.service';
import { Card } from '../../shared/card';
import { ErrorState } from '../../shared/states';

interface RateRow { term: number | null; percent: number | null }

@Component({
  selector: 'app-payroll-deduction-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, ErrorState, FormsModule],
  templateUrl: './payroll-deduction-settings.html',
})
export class PayrollDeductionSettings {
  private readonly payroll = inject(PayrollService);
  private readonly destroy = inject(DestroyRef);
  protected readonly draft = signal<Settings | null>(null);
  protected readonly rates = signal<RateRow[]>([]);
  protected readonly loadingError = signal(false);
  protected readonly saving = signal(false);
  protected readonly saved = signal(false);
  protected readonly error = signal('');
  protected readonly input = 'h-10 rounded-control border border-cr-line bg-cr-surface px-3 text-sm w-full';

  constructor() { this.load(); }

  protected load(): void {
    this.loadingError.set(false);
    this.payroll.developerDeductionSettings().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => this.populate(settings),
      error: () => this.loadingError.set(true),
    });
  }

  protected set<K extends keyof Settings>(key: K, value: Settings[K]): void {
    this.draft.update((draft) => draft && { ...draft, [key]: value });
    this.saved.set(false);
  }

  protected setRate(index: number, key: keyof RateRow, value: number | null): void {
    this.rates.update((rows) => rows.map((row, i) => i === index ? { ...row, [key]: value } : row));
    this.saved.set(false);
  }

  protected addRate(): void {
    const limit = this.draft()?.loan_max_cutoffs ?? 0;
    const used = new Set(this.rates().map((row) => row.term));
    const term = Array.from({ length: Math.max(0, Math.min(limit, 60)) }, (_, index) => index + 1)
      .find((cutoffs) => !used.has(cutoffs));
    if (term === undefined) return;
    this.rates.update((rows) => [...rows, { term, percent: 0 }]);
    this.saved.set(false);
  }

  protected removeRate(index: number): void {
    this.rates.update((rows) => rows.filter((_, i) => i !== index));
    this.saved.set(false);
  }

  protected save(): void {
    const draft = this.draft();
    const rows = this.rates();
    if (!draft || this.saving()) return;
    this.saved.set(false);
    this.error.set('');

    if (!Number.isInteger(draft.loan_max_cutoffs) || draft.loan_max_cutoffs < 1 || draft.loan_max_cutoffs > 60 ||
        ![draft.loan_max_amount_cents, draft.cash_advance_max_amount_cents].every(
          (cents) => Number.isInteger(cents) && cents >= 1 && cents <= 100_000_000)) {
      this.error.set('Enter a maximum of 1–60 cutoffs and valid peso limits with up to two decimal places.');
      return;
    }

    const martTerm = draft.mart_loan_term;
    if (martTerm != null && (!Number.isInteger(martTerm) || martTerm < 1 || martTerm > draft.loan_max_cutoffs)) {
      this.error.set('Choose a Mart conversion term within the maximum number of loan cutoffs.');
      return;
    }

    const rates = rows.map(({ term, percent }) => ({ term: term ?? 0, rate_bp: this.cents(percent) }));
    if (rates.some(({ term, rate_bp }) => !Number.isInteger(term) || term < 1 || term > draft.loan_max_cutoffs ||
        !Number.isInteger(rate_bp) || rate_bp < 0 || rate_bp > 10_000) || new Set(rates.map((row) => row.term)).size !== rates.length) {
      this.error.set('Enter one rate per term, with a cutoff count within the loan limit and a percentage from 0 to 100 with up to two decimal places.');
      return;
    }

    this.saving.set(true);
    this.payroll.saveDeductionSettings({ ...draft, loan_rates: rates }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => {
        this.populate(settings);
        this.saving.set(false);
        this.saved.set(true);
      },
      error: (response) => {
        this.saving.set(false);
        this.error.set(response.error?.message ?? 'Could not save payroll deduction settings.');
      },
    });
  }

  protected cents(value: number | null): number {
    if (value === null || !/^\d+(\.\d{1,2})?$/.test(String(value))) return NaN;
    return Math.round(value * 100);
  }

  private populate(settings: Settings): void {
    this.draft.set(settings);
    this.rates.set(settings.loan_rates.map(({ term, rate_bp }) => ({ term, percent: rate_bp / 100 })));
  }
}
