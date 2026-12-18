import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import { MoneyInput } from '../../shared/money-input';
import { PricingService } from '../../services/pricing/pricing.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';

@Component({
  selector: 'app-quote-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, Field, ReactiveFormsModule, RouterLink],
  templateUrl: './quote-settings.html',
})
export class QuoteSettings {
  private readonly pricingApi = inject(PricingService);
  private readonly destroy = inject(DestroyRef);

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none';

  protected readonly settingsLoaded = signal(false);
  protected readonly settingsLoading = signal(false);
  protected readonly settingsSaving = signal(false);
  protected readonly settingsError = signal('');
  protected readonly settingsSaved = signal(false);
  protected readonly currency = signal('PHP');
  protected readonly settingsForm = inject(FormBuilder).group({ dropRate: [null as number | null] });

  constructor() { this.loadSettings(); }

  protected loadSettings(): void {
    if (this.settingsLoading()) return;
    this.settingsLoading.set(true);
    this.settingsLoaded.set(false);
    this.settingsError.set('');
    this.settingsSaved.set(false);
    this.settingsForm.reset();

    this.pricingApi.quoteSettings().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: ({ additional_drop_cents, currency }) => {
        this.currency.set(currency ?? 'PHP');
        this.settingsForm.reset({ dropRate: additional_drop_cents / 100 });
        this.settingsLoaded.set(true);
        this.settingsLoading.set(false);
      },
      error: () => {
        this.settingsError.set('Could not load quote settings.');
        this.settingsLoading.set(false);
      },
    });
  }

  protected saveSettings(): void {
    if (this.settingsSaving() || this.settingsLoading()) return;
    const { dropRate } = this.settingsForm.getRawValue();
    const cents = Math.round((dropRate ?? 0) * 100);
    this.settingsSaved.set(false);
    if (dropRate === null || !Number.isFinite(dropRate) || dropRate < 0 || dropRate > 1_000_000
      || Math.abs(dropRate * 100 - cents) > 0.000001) {
      this.settingsError.set('Enter a rate from 0 to 1,000,000 with up to two decimal places.');
      return;
    }

    this.settingsError.set('');
    this.settingsSaving.set(true);
    this.pricingApi.saveQuoteSettings({ additional_drop_cents: cents })
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: ({ additional_drop_cents }) => {
          this.settingsForm.reset({ dropRate: additional_drop_cents / 100 });
          this.settingsSaving.set(false);
          this.settingsSaved.set(true);
        },
        error: (response: HttpErrorResponse) => {
          this.settingsError.set(response.status === 422
            ? response.error?.message ?? 'Check the rate and try again.'
            : 'Could not save the rate. Try again.');
          this.settingsSaving.set(false);
        },
      });
  }
}
