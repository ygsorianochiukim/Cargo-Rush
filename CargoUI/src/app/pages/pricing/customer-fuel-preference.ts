import { ChangeDetectionStrategy, Component, DestroyRef, effect, inject, input, linkedSignal, output, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { CustomerFuelPreference, CustomerFuelPreferenceResult } from '../../models/pricing/pricing.model';
import { PricingService } from '../../services/pricing/pricing.service';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';

@Component({
  selector: 'app-customer-fuel-preference',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Field, ReactiveFormsModule],
  template: `
    <section aria-label="Fuel preference" class="mb-4 rounded-control border border-cr-line bg-cr-surface p-3 sm:p-4">
      <h3 class="mb-1 text-sm font-semibold">Fuel preference</h3>
      <p class="text-xs text-cr-ink-muted">Applies to this customer’s fuel-adjusted rates on new quotes and bookings.</p>

      @if (editable()) {
        <form [formGroup]="form" (input)="clearFeedback()" (ngSubmit)="save()" class="mt-3 flex flex-wrap items-end gap-3">
          <app-field label="Diesel adjustment" class="w-full sm:max-w-64">
            <select formControlName="mode" [class]="inputClass">
              <option value="live">Use latest recorded diesel price</option>
              <option value="fixed">Use a fixed diesel price</option>
              <option value="none">No diesel adjustment</option>
            </select>
          </app-field>
          @if (mode() === 'fixed') {
            <app-field [label]="'Fixed diesel price (' + currency() + '/L)'" [error]="priceError()" class="w-full sm:max-w-48" required>
              <input formControlName="price" [class]="inputClass + ' cr-num'" type="text" moneyInput min="0.01" max="1000" step="0.01" />
            </app-field>
          }
          <button type="submit" [disabled]="saving() || !form.dirty"
            class="h-10 rounded-control bg-cr-blue px-3 text-sm font-semibold text-cr-surface hover:bg-cr-blue-hover disabled:opacity-50">
            {{ saving() ? 'Saving…' : 'Save fuel preference' }}
          </button>
        </form>
        @if (message()) { <p role="status" class="mt-2 text-sm text-cr-success">{{ message() }}</p> }
        @if (saveError()) { <p role="alert" class="mt-2 text-sm text-cr-red">{{ saveError() }}</p> }
      } @else {
        <p class="mt-2 text-sm font-semibold">
          @switch (saved().mode) {
            @case ('fixed') { Fixed diesel price at {{ fmt.pesos(saved().price_per_litre_cents ?? 0, currency()) }}/L }
            @case ('none') { No diesel adjustment }
            @default { Latest recorded diesel price }
          }
        </p>
      }
    </section>
  `,
})
export class CustomerFuelPreferencePanel {
  readonly customerId = input.required<string>();
  readonly preference = input.required<CustomerFuelPreference>();
  readonly editable = input.required<boolean>();
  readonly currency = input.required<string>();
  readonly preferenceSaved = output<CustomerFuelPreferenceResult>();

  private readonly pricing = inject(PricingService);
  private readonly destroy = inject(DestroyRef);
  protected readonly fmt = fmt;
  protected readonly saved = linkedSignal(() => this.preference());
  protected readonly form = inject(FormBuilder).nonNullable.group({
    mode: 'live' as CustomerFuelPreference['mode'],
    price: [null as number | null],
  });
  protected readonly mode = toSignal(this.form.controls.mode.valueChanges, { initialValue: 'live' });
  protected readonly saving = signal(false);
  protected readonly message = signal('');
  protected readonly saveError = signal('');
  protected readonly priceError = signal<string | null>(null);
  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none';

  constructor() {
    effect(() => {
      const { mode, price_per_litre_cents } = this.saved();
      this.form.reset({ mode, price: price_per_litre_cents === null ? null : price_per_litre_cents / 100 });
    });
  }

  protected clearFeedback(): void {
    this.priceError.set(null);
    this.saveError.set('');
    this.message.set('');
  }

  protected save(): void {
    if (!this.editable() || this.saving() || !this.form.dirty) return;
    this.clearFeedback();
    const { mode, price } = this.form.getRawValue();
    const cents = price === null ? null : Math.round(price * 100);
    if (mode === 'fixed' && (price === null || cents === null || !Number.isFinite(price)
      || cents < 1 || cents > 100_000 || Math.abs(price * 100 - cents) > 0.000001)) {
      this.priceError.set('Enter a price from 0.01 to 1,000 with up to two decimal places.');
      return;
    }

    this.saving.set(true);
    this.form.disable({ emitEvent: false });
    this.pricing.saveCustomerFuelPreference(this.customerId(), { mode, price_per_litre_cents: mode === 'fixed' ? cents : null })
      .pipe(takeUntilDestroyed(this.destroy), finalize(() => {
        this.saving.set(false);
        this.form.enable({ emitEvent: false });
      }))
      .subscribe({
        next: (preference) => {
          this.saved.set(preference);
          this.form.markAsPristine();
          this.message.set('Fuel preference saved.');
          this.preferenceSaved.emit(preference);
        },
        error: () => this.saveError.set('Could not save the fuel preference. Try again.'),
      });
  }
}
