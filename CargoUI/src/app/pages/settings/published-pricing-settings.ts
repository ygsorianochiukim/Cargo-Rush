import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import {
  PublishedPricingService, PublishedPricingSettings, QuoteSource,
} from '../../services/pricing/published-pricing.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { ErrorState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-published-pricing-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, Field, ReactiveFormsModule, RouterLink, SkeletonRows],
  template: `
    <app-card heading="Default quotation pricing" icon="tag">
      @if (settings(); as current) {
        <p class="mb-3 text-sm text-cr-ink-muted">
          Choose the pricing method that opens first in Quotations for this company.
        </p>
        <form [formGroup]="form" (ngSubmit)="save()" class="max-w-md space-y-3">
          <app-field label="Default pricing method">
            <select formControlName="source"
              class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none">
              <option value="published" [disabled]="!current.available">Published freight · Road2Go 2026</option>
              <option value="per-km">Route quote by distance or weight</option>
              <option value="distance">Distance-band trip pricing</option>
            </select>
          </app-field>
          @if (current.available) {
            <a class="inline-block text-sm font-semibold text-cr-blue hover:underline" routerLink="/customer-pricing"
              [queryParams]="{ view: 'default' }">Browse rate cards</a>
          } @else {
            <p class="text-sm text-cr-ink-muted">The Road2Go 2026 rate book is awaiting setup.</p>
          }
          @if (message()) { <p class="text-sm text-cr-success" role="status">{{ message() }}</p> }
          @if (error()) { <p class="text-sm text-cr-red" role="alert">{{ error() }}</p> }
          <div>
            <button type="submit" class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50"
              [disabled]="saving() || !form.dirty || form.controls.source.value === current.default_source">
              {{ saving() ? 'Saving…' : 'Save default pricing' }}
            </button>
          </div>
        </form>
      } @else if (error()) {
        <app-error-state [message]="error()" (retry)="reload()" />
      } @else {
        <app-skeleton-rows [count]="2" />
      }
    </app-card>
  `,
})
export class PublishedPricingSettingsCard {
  private readonly api = inject(PublishedPricingService);
  private readonly destroy = inject(DestroyRef);
  protected readonly settings = signal<PublishedPricingSettings | null>(null);
  protected readonly form = inject(FormBuilder).nonNullable.group({ source: 'distance' as QuoteSource });
  protected readonly saving = signal(false);
  protected readonly message = signal('');
  protected readonly error = signal('');

  constructor() {
    this.reload();
  }

  refresh(): void {
    if (this.form.pristine && !this.saving()) this.reload();
  }

  protected reload(): void {
    this.error.set('');
    this.api.settings().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => this.setSettings(settings),
      error: () => this.error.set('Could not load default quotation pricing.'),
    });
  }

  protected save(): void {
    const settings = this.settings();
    const source = this.form.controls.source.value;
    if (!settings || this.saving() || source === settings.default_source) return;

    this.error.set('');
    this.message.set('');
    this.saving.set(true);
    this.form.disable();
    this.api.save(source).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (saved) => {
        this.setSettings(saved);
        this.form.enable();
        this.saving.set(false);
        this.message.set('Default pricing saved.');
      },
      error: () => {
        this.form.enable();
        this.saving.set(false);
        this.error.set('Could not save default pricing. Try again.');
      },
    });
  }

  private setSettings(settings: PublishedPricingSettings): void {
    this.settings.set(settings);
    this.form.reset({ source: settings.default_source });
  }
}
