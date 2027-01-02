import { CurrencyPipe, DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

const ACTIVITY_LABELS: Record<string, string> = {
  billing_receipt: 'Billing payment received',
  billing_receipt_reversal: 'Billing payment reversed',
  budget_approval: 'Budget approved',
  owner_payout: 'Truck owner payout',
  trucker_payout: 'Trucker payout',
  supplier_payment: 'Supplier payment',
  supplier_payment_reversal: 'Supplier payment reversed',
  expense_payment: 'Expense paid',
  expense_payment_reversal: 'Expense payment reversed',
  cash_advance_payout: 'Cash advance disbursed',
  loan_payout: 'Loan disbursed',
  payroll_payment: 'Payroll paid',
  payroll_remittance: 'Payroll remittance',
  trip_allowance: 'Trip allowance',
  budget_approval_reversal: 'Budget approval reversed',
  transfer_reversal: 'Fund transfer reversed',
  budget_disbursement: 'Budget disbursed',
  budget_paid: 'Budget payout recorded',
  balance_edit: 'Manual balance entry',
};

interface FundEntry {
  id: number;
  kind: string;
  approver_name: string | null;
  recorder_name?: string | null;
  recorded_at: string;
  savings_change_cents: number;
  coop_change_cents?: number;
  checking_change_cents: number;
  cash_on_hand_change_cents: number;
  company_fund_after_cents: number | null;
  budget_subcategory?: string | null;
  funding_source?: 'checking' | 'cash_on_hand' | 'savings' | 'coop' | null;
}

interface FundHistory {
  entries: FundEntry[];
  page: number;
  last_page: number;
  total: number;
}

@Component({
  selector: 'app-cash-flow-history',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, CurrencyPipe, DatePipe, FormsModule],
  templateUrl: './cash-flow-history.html',
  styleUrls: ['../../shared/report-controls.css', './cash-flow-history.css'],
})
export class CashFlowHistory {
  protected readonly amountHeadings = ['Savings', 'Checking', 'Cash on hand', 'COOP', 'Fund change', 'Fund after'];
  private readonly sourceNames = { checking: 'Checking', cash_on_hand: 'Cash on Hand', savings: 'Savings', coop: 'COOP' };
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private applied = { from: '', to: '', type: '' };

  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly type = signal('');
  protected readonly result = signal<FundHistory | null>(null);
  protected readonly loading = signal(false);
  protected readonly failed = signal(false);

  constructor() {
    this.load();
  }

  protected apply(): void {
    this.applied = { from: this.from(), to: this.to(), type: this.type() };
    this.load();
  }

  protected load(page = 1): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.failed.set(false);
    this.api.get<FundHistory>('shareholders/cash-flow/history', { ...this.applied, page })
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.loading.set(false)))
      .subscribe({
        next: result => this.result.set(result),
        error: () => this.failed.set(true),
      });
  }

  protected paymentSource(entry: FundEntry): string | null {
    if (entry.funding_source) return this.sourceNames[entry.funding_source];
    if (entry.kind === 'transfer' || entry.kind === 'savings_refund' || entry.kind === 'budget_approval') {
      if (entry.savings_change_cents < 0) return this.sourceNames.savings;
      if (entry.checking_change_cents < 0) return this.sourceNames.checking;
      if (entry.cash_on_hand_change_cents < 0) return this.sourceNames.cash_on_hand;
    }
    return null;
  }

  protected label(entry: FundEntry): string {
    if (entry.kind === 'savings_refund') {
      return entry.checking_change_cents < 0 ? 'Refund from Checking to Savings' : 'Refund from Cash on hand to Savings';
    }
    if (entry.kind === 'transfer') {
      if ((entry.coop_change_cents ?? 0) > 0) return 'Savings to COOP';
      return entry.checking_change_cents > 0 ? 'Savings to Checking' : 'Savings to Cash on hand';
    }
    if (entry.kind === 'budget_approval' && entry.cash_on_hand_change_cents > 0) {
      return 'Approved budget moved to Cash on hand';
    }
    return ACTIVITY_LABELS[entry.kind] ?? 'Fund movement';
  }
}
