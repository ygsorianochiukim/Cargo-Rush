import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';

interface SenderSettings {
  invoice_sender_email: string | null;
  invoice_sender_name: string | null;
  next_billing_number: number;
  minimum_billing_number: number;
}

@Component({
  selector: 'app-invoice-email-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Field, ReactiveFormsModule],
  template: `
    <app-card heading="Billing invoice settings" icon="inbox">
      @if (ready()) {
        <form [formGroup]="form" (ngSubmit)="save()" class="space-y-3">
          <div class="grid gap-3 @min-[32rem]:grid-cols-2 @min-[56rem]:grid-cols-3">
            <app-field label="Sender email" hint="Use an address authorized by your n8n mail provider. Leave blank to pause automatic invoice emails.">
              <input formControlName="invoice_sender_email" type="email" maxlength="254" [readOnly]="saving()" [class]="inputClass" />
            </app-field>
            <app-field label="Sender name" hint="Defaults to the company name.">
              <input formControlName="invoice_sender_name" maxlength="120" [readOnly]="saving()" [class]="inputClass" />
            </app-field>
            <app-field label="Next customer invoice number" [hint]="minimum() === 0
              ? 'Leave blank to start at 000, or enter a starting number.'
              : 'Leave blank to use the number after the last issued invoice.'">
              <input formControlName="next_billing_number" type="number" [min]="minimum()" max="999999999" step="1" [readOnly]="saving()" [class]="inputClass" />
            </app-field>
          </div>
          <button type="submit" [disabled]="saving() || form.invalid || form.pristine"
            class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50">
            {{ saving() ? 'Saving…' : 'Save settings' }}
          </button>
          @if (saved()) { <span class="ml-3 text-sm text-cr-success" role="status">Settings saved.</span> }
        </form>
      } @else if (!error()) {
        <p class="text-sm text-cr-ink-muted" role="status">Loading billing invoice settings…</p>
      }
      @if (error(); as message) {
        <p class="mt-2 text-sm text-cr-red" role="alert">{{ message }}</p>
        @if (!ready()) {
          <button type="button" class="mt-2 text-sm font-semibold text-cr-blue" (click)="load()">Try again</button>
        }
      }
    </app-card>
  `,
})
export class InvoiceEmailSettings {
  private readonly api = inject(ApiService);
  private readonly destroy = inject(DestroyRef);
  private readonly fb = inject(FormBuilder).nonNullable;
  protected readonly form = this.fb.group({
    invoice_sender_email: ['', [Validators.email, Validators.maxLength(254)]],
    invoice_sender_name: ['', Validators.maxLength(120)],
    next_billing_number: this.fb.control<number | null>(0, [
      Validators.pattern(/^\d+$/), Validators.max(999999999),
    ]),
  });
  protected readonly inputClass = 'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm';
  protected readonly ready = signal(false);
  protected readonly minimum = signal(0);
  protected readonly saving = signal(false);
  protected readonly saved = signal(false);
  protected readonly error = signal('');

  constructor() {
    this.load();
  }

  protected load(): void {
    this.error.set('');
    this.api.get<SenderSettings>('automation/invoice-email').pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => {
        this.populate(settings);
        this.ready.set(true);
      },
      error: () => this.error.set('Could not load billing invoice settings.'),
    });
  }

  protected save(): void {
    if (!this.ready() || this.saving() || this.form.invalid || this.form.pristine) return;
    const { invoice_sender_email, invoice_sender_name, next_billing_number } = this.form.getRawValue();
    this.saving.set(true);
    this.saved.set(false);
    this.error.set('');
    this.api.put<SenderSettings>('automation/invoice-email', {
      invoice_sender_email: invoice_sender_email.trim() || null,
      invoice_sender_name: invoice_sender_name.trim() || null,
      ...(this.form.controls.next_billing_number.dirty ? { next_billing_number } : {}),
    }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => {
        this.populate(settings);
        this.saving.set(false);
        this.saved.set(true);
      },
      error: (error) => {
        this.saving.set(false);
        this.error.set(error.error?.message ?? 'Could not save billing invoice settings.');
      },
    });
  }

  private populate(settings: SenderSettings): void {
    this.minimum.set(settings.minimum_billing_number);
    this.form.reset({
      invoice_sender_email: settings.invoice_sender_email ?? '',
      invoice_sender_name: settings.invoice_sender_name ?? '',
      next_billing_number: settings.next_billing_number,
    });
  }
}
