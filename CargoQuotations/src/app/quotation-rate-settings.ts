import { HttpErrorResponse } from '@angular/common/http';
import { NgTemplateOutlet } from '@angular/common';
import {
  afterNextRender, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject, Injector, output, signal,
  viewChild, viewChildren,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormArray, FormBuilder, FormControl, FormGroup, FormRecord, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize } from 'rxjs';
import {
  newRouteVehicles, pricesByDistance, pricesByWeight, RouteRateChange, routePricingSummary, routeRateDraft, RouteRateSettings, routeRateSettings,
} from '../../../shared/quotations/route-rate-settings';
import { QuotationSettings, QuotationSettingsApi } from './quotation-settings-api';
import { TruckingChargeSettings } from './trucking-charge-settings';

@Component({
  selector: 'app-quotation-rate-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [NgTemplateOutlet, ReactiveFormsModule, TruckingChargeSettings],
  templateUrl: './quotation-rate-settings.html',
})
export class QuotationRateSettings {
  readonly ratesSaved = output<QuotationSettings>();

  private readonly api = inject(QuotationSettingsApi);
  private readonly destroy = inject(DestroyRef);
  private readonly injector = inject(Injector);
  private readonly addButton = viewChild<ElementRef<HTMLButtonElement>>('addButton');
  private readonly vehicleNames = viewChildren<ElementRef<HTMLInputElement>>('vehicleName');
  protected readonly settings = signal<QuotationSettings | null>(null);
  protected readonly state = signal<'loading' | 'sign-in' | 'forbidden' | 'error' | 'ready'>('loading');
  protected readonly saving = signal(false);
  protected readonly signing = signal(false);
  protected readonly saved = signal(false);
  protected readonly pricingSummary = routePricingSummary;
  protected readonly pricesByWeight = pricesByWeight;
  protected readonly pricesByDistance = pricesByDistance;
  protected readonly error = signal('');
  protected readonly rates = new FormRecord<ReturnType<typeof rateForm>>({});
  protected readonly newVehicles = new FormArray<FormGroup<{
    name: FormControl<string>; cbm: FormControl<number | null>; pricing: ReturnType<typeof rateForm>;
  }>>([]);
  protected readonly form = new FormGroup({ rates: this.rates, newVehicles: this.newVehicles });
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

  protected addVehicle(): void {
    this.saved.set(false);
    this.error.set('');
    this.newVehicles.push(new FormGroup({
      name: new FormControl('', { nonNullable: true }),
      cbm: new FormControl<number | null>(null),
      pricing: rateForm(),
    }));
    this.focusVehicle(this.newVehicles.length - 1);
  }

  protected removeVehicle(index: number): void {
    this.newVehicles.removeAt(index);
    this.error.set('');
    this.focusVehicle(Math.min(index, this.newVehicles.length - 1));
  }

  private focusVehicle(index: number): void {
    afterNextRender(() => {
      (this.vehicleNames()[index] ?? this.addButton())?.nativeElement.focus();
    }, { injector: this.injector });
  }

  protected save(): void {
    if (this.saving() || this.signing()) return;
    this.error.set('');
    this.saved.set(false);
    const vehicles = newRouteVehicles(this.newVehicles.getRawValue());
    if (typeof vehicles === 'string') {
      this.error.set(vehicles);
      return;
    }

    const changes: RouteRateChange[] = [];
    for (const [id, control] of Object.entries(this.rates.controls)) {
      if (!control.dirty) continue;
      const pricing = routeRateSettings(control.getRawValue());
      if (typeof pricing === 'string') {
        const size = this.settings()?.truck_sizes.find((truck) => truck.id === id);
        this.error.set(size ? `${size.name}. ${pricing}` : pricing);
        return;
      }
      const { mode, rate, includedKm, distanceBase, includedKg, weightBase, excessKgRate } = control.controls;
      const distanceChanged = pricesByDistance(mode.value);
      const weightChanged = pricesByWeight(mode.value);
      changes.push({ id,
        ...(mode.dirty ? { quotation_pricing_mode: pricing.quotation_pricing_mode } : {}),
        ...(distanceChanged && rate.dirty ? { quotation_per_km_cents: pricing.quotation_per_km_cents } : {}),
        ...(distanceChanged && (includedKm.dirty || distanceBase.dirty) ? { quotation_distance_tier: pricing.quotation_distance_tier } : {}),
        ...(weightChanged && (includedKg.dirty || weightBase.dirty || excessKgRate.dirty) ? { quotation_weight_tier: pricing.quotation_weight_tier } : {}),
      });
    }
    if (!changes.length && !vehicles.length) return;

    this.saving.set(true);
    this.api.save(changes, vehicles).pipe(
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
          : 'Could not save route quotation settings. Try again.');
      },
    });
  }

  private apply(settings: QuotationSettings): void {
    this.newVehicles.clear();
    for (const id of Object.keys(this.rates.controls)) this.rates.removeControl(id);
    for (const size of settings.truck_sizes) {
      this.rates.addControl(size.id, rateForm(size));
    }
    this.form.markAsPristine();
    this.settings.set(settings);
    this.saved.set(false);
    this.state.set('ready');
  }

  protected requireAccess(error: HttpErrorResponse): boolean {
    if (![401, 403, 419].includes(error.status)) return false;

    this.settings.set(null);
    this.saved.set(false);
    this.state.set(error.status === 403 ? 'forbidden' : 'sign-in');
    return true;
  }
}

function rateForm(settings?: RouteRateSettings) {
  const draft = routeRateDraft(settings);
  return new FormGroup({
    mode: new FormControl(draft.mode, { nonNullable: true }),
    rate: new FormControl(draft.rate),
    includedKm: new FormControl(draft.includedKm),
    distanceBase: new FormControl(draft.distanceBase),
    includedKg: new FormControl(draft.includedKg),
    weightBase: new FormControl(draft.weightBase),
    excessKgRate: new FormControl(draft.excessKgRate),
  });
}
