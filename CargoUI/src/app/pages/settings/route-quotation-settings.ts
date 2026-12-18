import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, FormRecord, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import {
  RouteQuotationOptions, RouteQuotationRate, RouteQuotationService,
} from '../../services/pricing/route-quotation.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { MoneyInput } from '../../shared/money-input';
import { ErrorState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-route-quotation-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, Field, MoneyInput, ReactiveFormsModule, RouterLink, SkeletonRows],
  template: `
    <app-card heading="Route quotation rates" icon="map-pin">
      @if (options(); as settings) {
        <p class="mb-3 text-sm text-cr-ink-muted">The quote multiplies the one-way road distance by the rate for the selected truck size.</p>
        @if (settings.used_by_portal) {
          <p class="mb-3 text-sm text-cr-ink-muted">Saved rates are also used on the public Quotations portal.</p>
        }
        @if (settings.truck_sizes.length) {
          <form [formGroup]="form" (ngSubmit)="save()" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
              @for (size of settings.truck_sizes; track size.id) {
                <app-field [label]="size.name + (size.cbm ? ' · ' + size.cbm + ' CBM' : '') + ' (₱/km)'">
                  <input moneyInput [formControlName]="size.id" [attr.name]="size.id" [min]="0.01" [max]="999999.99" placeholder="No rate"
                    class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none" />
                </app-field>
              }
            </div>
            <p class="text-sm text-cr-ink-muted">Leave a rate blank to make that truck size unavailable for route quotes.</p>
            @if (error()) { <p role="alert" class="text-sm text-cr-red">{{ error() }}</p> }
            @if (saved()) { <p role="status" class="text-sm text-cr-success">Route quotation rates saved.</p> }
            <div class="flex flex-wrap items-center gap-3">
              <button type="submit" [disabled]="saving() || form.pristine"
                class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50">
                {{ saving() ? 'Saving…' : 'Save rates' }}
              </button>
              <a routerLink="/quotations" [queryParams]="{ pricing: 'per-km' }"
                class="text-sm font-semibold text-cr-blue hover:underline">Open route quote</a>
            </div>
          </form>
        } @else {
          <p class="text-sm text-cr-ink-muted">Add an active truck size under Fleet &amp; operations to set a rate.</p>
        }
      } @else if (error()) {
        <app-error-state [message]="error()" (retry)="load()" />
      } @else {
        <app-skeleton-rows [count]="2" />
      }
    </app-card>
  `,
})
export class RouteQuotationSettings {
  readonly ratesSaved = output<void>();

  private readonly api = inject(RouteQuotationService);
  private readonly destroy = inject(DestroyRef);
  protected readonly options = signal<RouteQuotationOptions | null>(null);
  protected readonly form = new FormRecord<FormControl<number | null>>({});
  protected readonly saving = signal(false);
  protected readonly saved = signal(false);
  protected readonly error = signal('');

  constructor() {
    this.load();
  }

  protected load(): void {
    this.error.set('');
    this.api.options().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (options) => this.applyOptions(options),
      error: () => this.error.set('Could not load route quotation rates.'),
    });
  }

  protected save(): void {
    if (this.saving() || this.form.pristine) return;
    this.saved.set(false);
    this.error.set('');

    const rates: RouteQuotationRate[] = [];
    for (const [id, control] of Object.entries(this.form.controls)) {
      if (!control.dirty) continue;
      const pesos = control.value;
      const cents = pesos === null ? null : Math.round(pesos * 100);
      if (control.invalid || (pesos !== null && cents !== null && Math.abs(pesos * 100 - cents) > 0.000001)) {
        this.error.set('Enter a rate from ₱0.01 to ₱999,999.99 with up to two decimal places, or leave it blank.');
        return;
      }
      rates.push({ id, quotation_per_km_cents: cents });
    }
    if (!rates.length) return;

    this.saving.set(true);
    this.form.disable();
    this.api.saveRates(rates).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (options) => {
        this.applyOptions(options);
        this.form.enable();
        this.saving.set(false);
        this.saved.set(true);
        this.ratesSaved.emit();
      },
      error: (response: HttpErrorResponse) => {
        this.form.enable();
        this.saving.set(false);
        this.error.set(response.status === 422
          ? response.error?.message ?? 'Check the rates and try again.'
          : 'Could not save route quotation rates. Try again.');
      },
    });
  }

  private applyOptions(options: RouteQuotationOptions): void {
    for (const id of Object.keys(this.form.controls)) this.form.removeControl(id);
    for (const size of options.truck_sizes) {
      const cents = size.quotation_per_km_cents;
      this.form.addControl(size.id, new FormControl(cents === null ? null : cents / 100));
    }
    this.form.markAsPristine();
    this.options.set(options);
  }
}
