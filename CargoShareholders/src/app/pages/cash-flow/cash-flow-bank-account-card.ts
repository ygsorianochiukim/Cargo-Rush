import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  input,
  model,
  signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { CashFlowBankAccount, CashFlowBankOption } from './cash-flow-bank-account';

const ADDITIONAL_BALANCES = [
  { key: 'cash_on_hand_cents', label: 'Cash on hand', minimum: 0 },
  { key: 'checking_balance_cents', label: 'Checking', minimum: -100_000_000_000 },
  { key: 'savings_balance_cents', label: 'Savings', minimum: -100_000_000_000 },
] as const;
type BalanceField = (typeof ADDITIONAL_BALANCES)[number]['key'];

@Component({
  selector: 'app-cash-flow-bank-account-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, CurrencyPipe, DatePipe, FormsModule, RouterLink],
  templateUrl: './cash-flow-bank-account-card.html',
  styleUrl: '../../shared/report-controls.css',
})
export class CashFlowBankAccountCard {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly endpoint = 'shareholders/cash-flow-account';

  readonly account = model.required<CashFlowBankAccount | null>();
  readonly canEdit = model.required<boolean>();
  readonly editable = input(false);

  protected readonly editing = signal(false);
  protected readonly choices = signal<CashFlowBankOption[] | null>(null);
  protected readonly selectedId = signal('');
  protected readonly balanceFields = ADDITIONAL_BALANCES;
  protected readonly additionalBalances = signal<Partial<Record<BalanceField, number | null>>>({});
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly saved = signal('');
  protected readonly companyFund = computed(() => this.account()?.company_fund_cents
    ?? this.balanceFields.reduce((total, { key }) => total + (this.account()?.[key] ?? 0), 0));
  protected readonly canSave = computed(
    () => !this.saving() && !!this.selectedId(),
  );

  protected edit(): void {
    if (!this.canEdit() || !this.editable() || this.loading()) return;
    this.editing.set(true);
    this.saved.set('');
    this.error.set('');
    this.choices.set(null);
    const account = this.account();
    this.additionalBalances.set(Object.fromEntries(this.balanceFields.map(({ key }) => {
      const cents = account?.[key];
      return [key, cents == null ? null : cents / 100];
    })));
    this.loading.set(true);
    this.api
      .get<CashFlowBankOption[]>(`${this.endpoint}/options`)
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (choices) => {
          this.choices.set(choices);
          this.selectedId.set(choices.find(({ id }) => id === this.account()?.id)?.id ?? '');
        },
        error: (error: HttpErrorResponse) => {
          if (error.status === 403) {
            this.lock();
          } else {
            this.error.set('The bank accounts could not be loaded.');
          }
        },
      });
  }

  protected cancel(): void {
    this.editing.set(false);
    this.error.set('');
  }

  protected setAdditionalBalance(field: BalanceField, pesos: number | null): void {
    this.additionalBalances.update(values => ({ ...values, [field]: pesos }));
  }

  protected save(form: HTMLFormElement): void {
    if (
      !this.canEdit() ||
      !this.editable() ||
      !this.canSave() ||
      !form.reportValidity()
    )
      return;
    this.saving.set(true);
    this.error.set('');
    const account = this.account();
    const savings = Math.round((this.additionalBalances().savings_balance_cents ?? 0) * 100);
    this.api
      .put<CashFlowBankAccount>(this.endpoint, {
        payment_source_id: this.selectedId(),
        remaining_balance_cents: account?.id === this.selectedId() ? account.remaining_balance_cents ?? savings : savings,
        fund_version: account?.fund_version ?? 0,
        ...Object.fromEntries(this.balanceFields.map(({ key }) => {
          const pesos = this.additionalBalances()[key];
          return [key, pesos == null ? null : Math.round(pesos * 100)];
        })),
      })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.saving.set(false)),
      )
      .subscribe({
        next: (account) => {
          this.account.set(account);
          this.canEdit.set(false);
          this.editing.set(false);
          this.saved.set('Cash Flow account and balances saved and locked.');
        },
        error: (error: HttpErrorResponse) => {
          if (error.status === 403) {
            this.lock();
          } else if (error.status === 422 && error.error?.errors?.payment_source_id) {
            this.choices.set(null);
            this.error.set(
              'That account is no longer available. Reload the list and choose an active bank account.',
            );
          } else if (error.status === 422) {
            this.error.set('Enter valid balances in Philippine pesos.');
          } else if (error.status === 409) {
            this.error.set(error.error?.message ?? 'Cash Flow changed. Refresh before saving.');
          } else {
            this.error.set('The bank account could not be saved. Try again.');
          }
        },
      });
  }

  private lock(): void {
    this.canEdit.set(false);
    this.editing.set(false);
    this.error.set('Editing is locked. A developer can grant one more edit.');
  }
}
