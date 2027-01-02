import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { catchError, of, switchMap } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { MoneyInput } from '../../shared/money-input';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';

interface CoopSummary {
  balance_cents: number;
  fund_version: number;
  approved_cents: number;
  pending_cents: number;
  page: number;
  last_page: number;
  entries: {
    id: number;
    posted_at: string;
    kind: string;
    amount_cents: number;
    detail: string | null;
    reference: string | null;
  }[];
}

@Component({
  selector: 'app-coop',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, RouterLink, FormsModule, MoneyInput, Modal, Icon, EmptyState, ErrorState, SkeletonRows],
  templateUrl: './coop.page.html',
})
export class CoopPage {
  private readonly api = inject(ApiService);
  protected readonly identity = inject(IdentityService);
  protected readonly fmt = fmt;
  protected readonly labels: Record<string, string> = {
    balance_edit: 'COOP balance adjustment',
    transfer: 'Transfer from Savings',
    transfer_reversal: 'Transfer reversed',
    cash_advance_payout: 'Cash advance',
    cash_advance_payout_reversal: 'Cash advance reversed',
  };
  private readonly query = signal({ page: 1 });
  protected readonly data = toSignal(toObservable(this.query).pipe(
    switchMap(query => this.api.get<CoopSummary>('finance/coop', query).pipe(
      catchError(() => of(false as const)),
    )),
  ));

  protected readonly editing = signal<CoopSummary | null>(null);
  protected readonly amount = signal<number | null>(null);
  protected readonly saving = signal(false);
  protected readonly notice = signal('');
  protected readonly error = signal('');
  protected readonly target = computed(() => {
    const amount = this.amount();
    if (amount === null || !Number.isFinite(amount) || amount < 0 || amount > 100_000_000_000) return null;
    const cents = Math.round(amount * 100);
    return Math.abs(amount - cents / 100) < 0.0000001 ? cents : null;
  });

  protected editBalance(summary: CoopSummary): void {
    this.amount.set(null);
    this.error.set('');
    this.notice.set('');
    this.editing.set(summary);
  }

  protected saveBalance(): void {
    const original = this.editing();
    const target = this.target();
    if (!original || this.saving() || !this.identity.can('finance.manage') ||
        target === null || target === original.balance_cents) return;

    this.saving.set(true);
    this.error.set('');
    this.api.put('finance/coop/balance', { balance_cents: target, fund_version: original.fund_version }).subscribe({
      next: () => {
        this.saving.set(false);
        this.editing.set(null);
        this.notice.set('COOP balance recorded at ' + fmt.pesos(target) + '.');
        this.load();
      },
      error: failure => {
        this.saving.set(false);
        if (failure.status === 409) {
          this.editing.set(null);
          this.notice.set('The balances changed. Check the refreshed COOP balance and try again.');
          this.load();
          return;
        }
        this.error.set(failure.error?.message ?? 'Could not confirm the update. Refresh COOP before trying again.');
      },
    });
  }

  protected load(page = 1): void {
    this.query.set({ page });
  }
}
