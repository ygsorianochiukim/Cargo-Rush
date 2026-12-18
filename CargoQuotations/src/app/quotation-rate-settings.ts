import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, FormControl, FormRecord, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize } from 'rxjs';
import { QuotationSettings, QuotationSettingsApi, TruckRateChange } from './quotation-settings-api';

@Component({
  selector: 'app-quotation-rate-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule],
  templateUrl: './quotation-rate-settings.html',
})
export class QuotationRateSettings {
  readonly ratesSaved = output<QuotationSettings>();

  private readonly api = inject(QuotationSettingsApi);
  private readonly destroy = inject(DestroyRef);
  protected readonly settings = signal<QuotationSettings | null>(null);
  protected readonly state = signal<'loading' | 'sign-in' | 'forbidden' | 'error' | 'ready'>('loading');
  protected readonly saving = signal(false);
  protected readonly signing = signal(false);
  protected readonly saved = signal(false);
  protected readonly error = signal('');
  protected readonly rates = new FormRecord<FormControl<number | null>>({});
  protected readonly credentials = inject(FormBuilder).nonNullable.group({
    email: ['', [Validators.required, Validators.email, Validators.maxLength(160)]],
    password: ['', Validators.required],
  });

  constructor() {
    this.load();
  }

  protected load(): void {
    this.state.set('loading');
    this.error.set('');
    this.api.load().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (settings) => this.apply(settings),
      error: (error: HttpErrorResponse) => {
        if (!this.requireAccess(error)) this.state.set('error');
      },
    });
  }

  protected signIn(): void {
    if (this.signing() || this.credentials.invalid) return;
    const { email, password } = this.credentials.getRawValue();
    this.signing.set(true);
    this.error.set('');
    this.api.signIn(email.trim(), password).pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => {
        this.signing.set(false);
        this.credentials.controls.password.reset();
      }),
    ).subscribe({
      next: (settings) => this.apply(settings),
      error: (error: HttpErrorResponse) => {
        if (error.status === 403) {
          this.requireAccess(error);
        } else if (error.status === 419 || error.status === 401) {
          this.error.set('Could not start a Cargo Rush session. Check that browser cookies are enabled and try again.');
        } else if (error.status === 422) {
          this.error.set(error.error?.errors?.email?.[0] ?? 'Check your email and password.');
        } else if (error.status === 429) {
          this.error.set('Too many sign-in attempts. Wait a moment and try again.');
        } else {
          this.error.set('Could not sign in. Try again.');
        }
      },
    });
  }

  protected signOut(): void {
    if (this.signing() || this.saving()) return;
    this.signing.set(true);
    this.error.set('');
    this.api.signOut().pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.signing.set(false)),
    ).subscribe({
      next: () => {
        this.settings.set(null);
        this.saved.set(false);
        this.state.set('sign-in');
      },
      error: (error: HttpErrorResponse) => {
        if (error.status === 401 || error.status === 419) {
          this.requireAccess(error);
        } else {
          this.error.set('Could not sign out. Try again.');
        }
      },
    });
  }

  protected save(): void {
    if (this.saving() || this.signing() || this.rates.pristine) return;
    this.error.set('');
    this.saved.set(false);
    const changes: TruckRateChange[] = [];
    for (const [id, control] of Object.entries(this.rates.controls)) {
      if (!control.dirty) continue;
      const pesos = control.value;
      const amount = pesos === null ? null : Math.round(pesos * 100);
      if (amount !== null && (amount < 1 || amount > 99999999
        || !Number.isFinite(amount) || Math.abs((pesos ?? 0) * 100 - amount) > 0.000001)) {
        this.error.set('Enter a rate from ₱0.01 to ₱999,999.99 with up to two decimal places, or leave it blank.');
        return;
      }
      changes.push({ id, quotation_per_km_cents: amount });
    }
    if (!changes.length) return;

    this.saving.set(true);
    this.api.save(changes).pipe(
      takeUntilDestroyed(this.destroy),
      finalize(() => this.saving.set(false)),
    ).subscribe({
      next: (settings) => {
        this.apply(settings);
        this.saved.set(true);
        this.ratesSaved.emit(settings);
      },
      error: (error: HttpErrorResponse) => {
        if (this.requireAccess(error)) return;
        this.error.set(error.status === 422
          ? error.error?.message ?? 'Check the rates and try again.'
          : 'Could not save route quotation rates. Try again.');
      },
    });
  }

  private apply(settings: QuotationSettings): void {
    for (const id of Object.keys(this.rates.controls)) this.rates.removeControl(id);
    for (const size of settings.truck_sizes) {
      const cents = size.quotation_per_km_cents;
      this.rates.addControl(size.id, new FormControl(cents === null ? null : cents / 100));
    }
    this.rates.markAsPristine();
    this.settings.set(settings);
    this.saved.set(false);
    this.state.set('ready');
  }

  private requireAccess(error: HttpErrorResponse): boolean {
    if (![401, 403, 419].includes(error.status)) return false;

    this.settings.set(null);
    this.saved.set(false);
    this.state.set(error.status === 403 ? 'forbidden' : 'sign-in');
    return true;
  }
}
