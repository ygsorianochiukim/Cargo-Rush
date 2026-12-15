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

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { CashFlowBankAccount, CashFlowBankOption } from './cash-flow-bank-account';

@Component({
  selector: 'app-cash-flow-bank-account-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, CurrencyPipe, DatePipe, FormsModule, RouterLink],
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
  protected readonly balance = signal<number | null>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly saved = signal(false);
  protected readonly canSave = computed(
    () => !this.saving() && !!this.selectedId() && Number.isFinite(this.balance()),
  );

  protected edit(): void {
    if (!this.canEdit() || !this.editable() || this.loading()) return;
    this.editing.set(true);
    this.saved.set(false);
    this.error.set('');
    this.choices.set(null);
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
          this.selectBank(choices.find(({ id }) => id === this.account()?.id)?.id ?? '');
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

  protected selectBank(id: string): void {
    this.selectedId.set(id);
    const account = this.account();
    this.balance.set(
      account?.id === id && account.remaining_balance_cents != null
        ? account.remaining_balance_cents / 100
        : null,
    );
  }

  protected cancel(): void {
    this.editing.set(false);
    this.error.set('');
  }

  protected save(form: HTMLFormElement): void {
    const balance = this.balance();
    if (
      !this.canEdit() ||
      !this.editable() ||
      !this.canSave() ||
      balance === null ||
      !form.reportValidity()
    )
      return;
    this.saving.set(true);
    this.error.set('');
    this.api
      .put<CashFlowBankAccount>(this.endpoint, {
        payment_source_id: this.selectedId(),
        remaining_balance_cents: Math.round(balance * 100),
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
          this.saved.set(true);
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
            this.error.set('Enter a valid remaining balance in Philippine pesos.');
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
