import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  effect,
  inject,
  input,
  model,
  signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { MoneyInput } from '../../shared/money-input';
import { IdentityService } from '../../services/identity/identity.service';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Subscription } from 'rxjs';

import { Employee } from '../../models/hr/hr.model';
import { StoreCredit, StoreCreditPayload, StoreCreditState } from '../../models/hr/payroll.model';
import { StoreCreditService } from '../../services/hr/payroll.service';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';

import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-employee-store-credits',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, TableView, Field, Icon, Modal, ReactiveFormsModule],
  template: `
    <app-modal
      [(open)]="open"
      [title]="employee().full_name"
      subtitle="Store tab — mini-mart pautang"
      icon="wallet"
      size="lg"
      [locked]="busy()"
    >
      @if (failure(); as message) {
        <p
          role="alert"
          class="mb-4 rounded-control bg-cr-red-bg px-3 py-2 text-[13px] font-medium text-cr-red"
        >
          {{ message }}
        </p>
      }

      <div>
        <div class="rounded-control border border-cr-line px-3 py-2.5">
          <p class="cr-meta">Outstanding</p>
          <p class="cr-num mt-0.5 text-[20px] leading-none font-semibold" aria-live="polite">
            {{ state() ? fmt.pesos(state()!.balance_cents) : '—' }}
          </p>
        </div>
      </div>

      @if ((state()?.balance_cents ?? 0) > 0) {
        <p class="mt-2 text-[12px] text-cr-ink-muted">
          @if (state()?.crew_loan_term; as term) {
            Crew payroll protects half of take-home pay before debt. With earnings, the unpaid Mart balance joins
            other eligible principal in one loan for up to {{ term }} cutoffs at 3% flat interest per cutoff.
          } @else if (state()?.mart_loan_term) {
            If loans, cash advances, and Mart Utang together exceed 50% of take-home pay before those deductions,
            payroll approval transfers the full Mart balance to a loan starting next cutoff.
          } @else {
            Each cutoff can deduct up to half of pay after other deductions. The unpaid balance carries forward.
          }
        </p>
      }

      <div role="group" aria-label="Payroll debt history" class="mt-4 flex flex-wrap gap-2">
        @for (tab of historyTabs; track tab.id) {
          <button type="button" [attr.aria-pressed]="historyTab() === tab.id" (click)="historyTab.set(tab.id)"
            class="rounded-control border border-cr-line px-3 py-2 text-sm font-semibold hover:bg-cr-tint aria-pressed:bg-cr-tint aria-pressed:text-cr-blue">
            {{ tab.label }}
          </button>
        }
      </div>

      @if (canManage() && historyTab() === 'mart') {
        @if (enteringExistingBalance()) {
          <form
            [formGroup]="existingBalanceForm"
            (ngSubmit)="addExistingBalance()"
            class="mt-5 rounded-control border border-cr-line p-3"
          >
            <h3 class="mb-2 text-sm font-semibold">Add existing balance</h3>
            <app-field label="Amount (₱)" required class="block max-w-xs">
              <input
                type="text" moneyInput
                min="0.01"
                step="0.01"
                required
                formControlName="amount"
                [class]="inputClass + ' cr-num'"
              />
            </app-field>
            <div class="mt-3 flex flex-wrap gap-2">
              <button
                type="submit"
                [disabled]="busy() || existingBalanceForm.invalid"
                class="h-10 rounded-control bg-cr-blue px-4 text-sm font-semibold text-cr-surface hover:bg-cr-blue-hover disabled:opacity-60"
              >
                {{ busy() ? 'Saving…' : 'Add balance' }}
              </button>
              <button
                type="button"
                [disabled]="busy()"
                (click)="setExistingBalanceMode(false)"
                class="h-10 rounded-control px-3 text-sm font-semibold text-cr-blue hover:bg-cr-tint"
              >
                Cancel
              </button>
            </div>
          </form>
        } @else {
          <form [formGroup]="form" class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-5">
            <app-field label="Date" class="sm:col-span-1">
              <input type="date" formControlName="charged_on" [class]="inputClass" />
            </app-field>
            <app-field label="What was taken" class="sm:col-span-2">
              <input
                type="text"
                formControlName="description"
                placeholder="3 kg rice, 2 tins"
                [class]="inputClass"
              />
            </app-field>
            <app-field label="Amount (₱)" class="sm:col-span-1">
              <input
                type="text" moneyInput
                step="0.01"
                min="0.01"
                formControlName="amount"
                [class]="inputClass + ' cr-num'"
              />
            </app-field>
            <app-field label="Kind" class="sm:col-span-1">
              <select formControlName="kind" [class]="inputClass">
                <option value="charge">Charge</option>
                <option value="payment">Payment</option>
              </select>
            </app-field>
          </form>

          <div class="mt-3 flex flex-wrap gap-2">
            <button
              type="button"
              class="h-10 rounded-control bg-cr-blue px-4 text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60"
              [disabled]="busy() || form.invalid"
              (click)="add()"
            >
              {{ busy() ? 'Saving…' : 'Add to the tab' }}
            </button>
            @if (allowExistingBalance()) {
              <button
                type="button"
                [disabled]="busy()"
                (click)="setExistingBalanceMode(true)"
                class="h-10 rounded-control border border-cr-blue px-4 text-sm font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-60"
              >
                Add existing balance
              </button>
            }
          </div>
        }
      }

      <div class="mt-5 border-t border-cr-line pt-4">
        @if (!state()) {
          <div class="cr-skeleton h-16 w-full"></div>
        } @else if (historyTab() === 'debt') {
          <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
              <thead><tr class="border-b border-cr-line"><th scope="col" class="py-2 pr-3">Cutoff</th><th scope="col" class="py-2 pr-3">Transaction</th><th scope="col" class="py-2 pr-3">Payroll status</th><th scope="col" class="py-2 text-right">Amount</th></tr></thead>
              <tbody class="divide-y divide-cr-line">
                @for (row of state()?.debt_transactions ?? []; track row.id) {
                  <tr>
                    <td class="py-2 pr-3 whitespace-nowrap">{{ fmt.date(row.period_end) }}</td>
                    <td class="py-2 pr-3">
                      {{ row.kind === 'loan' ? 'Loan' : 'Cash advance' }}
                      @if (row.note) { <span class="block text-xs text-cr-ink-muted">{{ row.note }}</span> }
                    </td>
                    <td class="py-2 pr-3">
                      @if (row.converted_cents && (row.collected_cents ?? 0) + row.converted_cents >= row.amount_cents) {
                        <span class="font-semibold text-cr-success">Settled via loan</span>
                      } @else {
                        <span class="capitalize">{{ row.payroll_status ?? 'recorded' }}</span>
                      }
                      @if (row.payroll_reference) { <span class="block text-xs text-cr-ink-muted">{{ row.payroll_reference }}</span> }
                    </td>
                    <td class="py-2 text-right whitespace-nowrap">
                      {{ fmt.pesos(row.amount_cents) }}
                      @if (row.converted_cents) {
                        <span class="block text-xs text-cr-ink-muted">{{ fmt.pesos(row.converted_cents) }} converted to a crew loan</span>
                      }
                      @if (row.collected_cents && row.collected_cents < row.amount_cents) {
                        <span class="block text-xs text-cr-ink-muted">{{ fmt.pesos(row.collected_cents) }} deducted so far</span>
                      }
                      @if (row.loan_interest_cents) { <span class="block text-xs text-cr-ink-muted">{{ fmt.pesos(row.loan_interest_cents) }} interest</span> }
                    </td>
                  </tr>
                } @empty {
                  <tr><td colspan="4" class="py-4 text-cr-ink-muted">No loan or cash advance transactions yet.</td></tr>
                }
              </tbody>
            </table>
          </div>
        } @else if (historyTab() === 'transitions') {
          <div class="grid gap-3">
            @for (row of state()?.mart_loan_transitions ?? []; track row.id) {
              <article class="rounded-control border border-cr-line p-3 text-sm">
                <p class="font-semibold">{{ fmt.pesos(row.principal_cents) }} transferred from Mart Utang to loan</p>
                @if (row.combined_principal_cents) {
                  <p>Combined crew loan principal {{ fmt.pesos(row.combined_principal_cents) }} · flat interest</p>
                }
                <p class="text-cr-ink-muted">{{ row.source_reference }} · cutoff {{ fmt.date(row.cutoff_end) }} · approved {{ fmt.dateTime(row.created_at) }}{{ row.recorded_by ? ' by ' + row.recorded_by : '' }}</p>
                <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                  <div><dt class="text-cr-ink-muted">Loan terms</dt><dd>{{ row.loan_term }} cutoffs at {{ row.loan_rate_bp / 100 }}% per cutoff</dd></div>
                  <div><dt class="text-cr-ink-muted">First repayment cutoff</dt><dd>{{ fmt.date(row.first_cutoff_end) }}</dd></div>
                  <div><dt class="text-cr-ink-muted">Total scheduled repayment</dt><dd>{{ fmt.pesos(row.total_repayment_cents) }}</dd></div>
                  <div><dt class="text-cr-ink-muted">Debt deduction limit at transfer</dt><dd>{{ fmt.pesos(row.deduction_limit_cents) }}</dd></div>
                </dl>
              </article>
            } @empty {
              <p class="py-2 text-sm text-cr-ink-muted">No Mart-to-loan transfers yet.</p>
            }
          </div>
        } @else if (rows(); as list) {
          @if (list.length === 0) {
            <p class="py-6 text-center text-[13px] text-cr-ink-muted">Nothing on this tab yet.</p>
          } @else {
            <app-table-view
              #records0
              [rows]="list"
              [fields]="['description', 'kind_label', 'outlet', 'charged_on', 'amount_cents']"
              label="Search store credit entries"
            >
              <table class="w-full border-collapse text-left text-[13px]">
                <thead>
                  <tr class="border-b border-cr-line">
                    <th class="py-2 pr-3 font-semibold">Date</th>
                    <th class="py-2 pr-3 font-semibold">What</th>
                    <th class="py-2 pr-3 text-right font-semibold">Amount</th>
                    <th class="py-2"></th>
                  </tr>
                </thead>
                <tbody>
                  @for (row of records0.page(); track row.id) {
                    <tr class="border-b border-cr-line/60">
                      <td class="py-2 pr-3 whitespace-nowrap">{{ fmt.date(row.charged_on) }}</td>
                      <td class="py-2 pr-3">
                        {{ row.description ?? row.kind_label }}
                        @if (row.outlet) {
                          <span class="text-cr-ink-muted"> · {{ row.outlet }}</span>
                        }
                        @if (row.from_payroll) {
                          <span class="text-cr-ink-muted"> · off a payslip</span>
                        }
                        @if (row.emart_receipt; as receipt) {
                          <details class="mt-1 text-xs text-cr-ink-muted">
                            <summary class="cursor-pointer font-semibold text-cr-blue">
                              View eMart receipt
                            </summary>
                            <ul class="mt-1 space-y-1">
                              @for (item of receipt.items; track $index) {
                                <li>
                                  {{ item.quantity }} × {{ item.name }} ·
                                  {{ fmt.pesos(item.price_cents) }} each
                                </li>
                              }
                            </ul>
                            <p class="mt-1">{{ receipt.authorization }}</p>
                            <p class="mt-1">
                              Authorized by {{ receipt.authorized_by }} on
                              {{ fmt.date(receipt.authorized_at) }}.
                            </p>
                          </details>
                        }
                      </td>
                      <td
                        class="cr-num py-2 pr-3 text-right whitespace-nowrap"
                        [class.text-cr-success]="row.sign < 0"
                      >
                        {{ row.sign < 0 ? '−' : '+' }}{{ fmt.pesos(row.amount_cents) }}
                      </td>
                      <td class="py-2 text-right">
                        @if (canManage() && !row.from_payroll && !row.from_emart && row.kind !== 'loan_transfer') {
                          <button
                            type="button"
                            aria-label="Remove line"
                            class="h-8 w-8 rounded-control text-cr-ink-muted transition-colors hover:bg-cr-red-bg hover:text-cr-red"
                            (click)="remove(row)"
                          >
                            <app-icon name="close" [size]="14" class="mx-auto" />
                          </button>
                        }
                      </td>
                    </tr>
                  }
                </tbody>
              </table>
            </app-table-view>
          }
        } @else {
          <div class="cr-skeleton h-16 w-full"></div>
        }
      </div>
    </app-modal>
  `,
})
export class EmployeeStoreCredits {
  private readonly store = inject(StoreCreditService);
  private readonly fb = inject(FormBuilder);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private ledgerRequest?: Subscription;

  readonly employee = input.required<Pick<Employee, 'id' | 'full_name'>>();
  readonly open = model(false);
  readonly allowExistingBalance = input(false);

  protected readonly fmt = fmt;
  protected readonly canManage = computed(() => this.identity.has('payroll.manage'));

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly state = signal<StoreCreditState | null>(null);
  protected readonly historyTabs = [
    { id: 'mart', label: 'Mart transactions' },
    { id: 'debt', label: 'Loans & cash advances' },
    { id: 'transitions', label: 'Transition history' },
  ] as const;
  protected readonly historyTab = signal<'mart' | 'debt' | 'transitions'>('mart');
  protected readonly rows = computed(() => this.state()?.rows ?? null);
  protected readonly busy = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly enteringExistingBalance = signal(false);
  protected readonly existingBalanceForm = this.fb.group({
    amount: this.fb.control<number | null>(null, [
      Validators.required,
      Validators.min(0.01),
      Validators.pattern(/^\d+(?:\.\d{1,2})?$/),
    ]),
  });

  protected readonly form = this.fb.group({
    charged_on: [new Date().toISOString().slice(0, 10), Validators.required],
    description: [''],
    amount: [0, [Validators.required, Validators.min(0.01)]],
    kind: ['charge'],
  });

  constructor() {
    effect(() => {
      if (this.open() && this.employee()) {
        this.failure.set(null);
        this.load();
      }
    });
  }

  protected add(): void {
    if (!this.canManage() || this.busy()) return;
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }

    const { charged_on, description, amount, kind } = this.form.getRawValue();
    this.record(
      {
        kind: kind as 'charge' | 'payment',
        amount_cents: Math.round(Number(amount ?? 0) * 100),
        description: description || null,
        charged_on: charged_on ?? undefined,
      },
      () => this.form.patchValue({ description: '', amount: 0 }),
    );
  }

  protected setExistingBalanceMode(open: boolean): void {
    this.enteringExistingBalance.set(open);
    this.existingBalanceForm.reset();
    this.failure.set(null);
  }

  protected addExistingBalance(): void {
    if (
      !this.canManage() ||
      !this.allowExistingBalance() ||
      !this.enteringExistingBalance() ||
      this.busy() ||
      this.existingBalanceForm.invalid
    )
      return;
    const cents = Math.round((this.existingBalanceForm.controls.amount.value ?? 0) * 100);
    if (!Number.isSafeInteger(cents) || cents < 1) {
      this.failure.set('Enter a valid amount in pesos.');
      return;
    }
    this.record(
      {
        kind: 'charge',
        amount_cents: cents,
        description: 'Existing balance',
      },
      () => this.setExistingBalanceMode(false),
    );
  }

  private record(payload: StoreCreditPayload, afterSave: () => void): void {
    this.busy.set(true);
    this.failure.set(null);
    this.store.add(this.employee().id, payload).subscribe({
      next: () => {
        this.busy.set(false);
        afterSave();
        this.load();
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.failure.set(this.messageFor(error));
      },
    });
  }

  protected remove(row: StoreCredit): void {
    if (!this.canManage() || this.busy()) return;
    this.busy.set(true);
    this.failure.set(null);

    this.store.remove(row.id).subscribe({
      next: () => {
        this.busy.set(false);
        this.load();
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.failure.set(this.messageFor(error));
      },
    });
  }

  private load(): void {
    this.ledgerRequest?.unsubscribe();
    this.ledgerRequest = this.store
      .forEmployee(this.employee().id)
      .pipe(takeUntilDestroyed(this.destroy))
      .subscribe({
        next: (state) => this.state.set(state),
        error: () => this.failure.set('Could not read this person’s tab.'),
      });
  }

  private messageFor(error: HttpErrorResponse): string {
    if (error.status === 422) {
      const errors = error.error?.errors as Record<string, string[]> | undefined;

      return (
        Object.values(errors ?? {})[0]?.[0] ??
        error.error?.message ??
        'Check the details and try again.'
      );
    }

    if (error.status === 0) return 'Cannot reach the server.';
    if (error.status === 403) return 'This account cannot change what somebody is paid.';

    return error.error?.message ?? `The server refused that request (${error.status}).`;
  }
}
