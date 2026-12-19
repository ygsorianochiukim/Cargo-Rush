import { CATALOG } from './rate-catalog';
import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import {
  blankQuote, calculateEstimate, canQuoteDelivery, canQuotePickup, canQuoteReturnDocs,
  Estimate, needsFuel, quoteDetails, SavedQuote,
} from '../../../shared/quotations/estimate';
import { EstimateSheet } from './estimate-sheet';
import { QuotationPdfButton } from './quotation-pdf-button';
import { QuoteStore } from './quote-store';
import { RouteTruckQuote } from './route-truck-quote';
import { fuelTier, Mode, MODES, SERVICES, TERMS } from '../../../shared/quotations/rates';

@Component({
  selector: 'app-quote-builder',
  imports: [EstimateSheet, NgTemplateOutlet, QuotationPdfButton, ReactiveFormsModule, RouteTruckQuote, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './builder.html',
})
export class Builder {
  private readonly store = inject(QuoteStore);
  private readonly route = inject(ActivatedRoute);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    ...blankQuote, serviceId: 'general', laneId: '',
  });
  private readonly values = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });
  protected readonly modes = MODES;
  protected readonly mode = signal<Mode>('air');
  protected readonly truckMethod = signal<'route' | 'published'>('route');
  protected readonly initialTruckId = signal('');
  protected readonly routeTrucking = computed(() => this.mode() === 'truck' && this.truckMethod() === 'route');
  protected readonly routeDetails = computed(() => quoteDetails({ ...blankQuote, ...this.values() }));
  protected readonly services = computed(() => SERVICES.filter((service) => service.mode === this.mode()));
  protected readonly service = computed(() => this.services().find(({ id }) => id === this.values().serviceId) ?? this.services()[0]);
  protected readonly lanes = computed(() => CATALOG[this.service().id]);
  protected readonly lane = computed(() => this.lanes().find(({ id }) => id === this.values().laneId));
  protected readonly direction = computed(() => this.values().direction ?? 'outbound');
  protected readonly terms = computed(() => TERMS[this.mode()]);
  protected readonly pickup = computed(() => canQuotePickup(this.service()));
  protected readonly delivery = computed(() => canQuoteDelivery(this.service(), this.direction()));
  protected readonly returnDocs = computed(() => canQuoteReturnDocs(this.service(), this.direction()));
  protected readonly fuel = computed(() => needsFuel(this.service(), this.direction()));
  protected readonly diesel = signal<number | null>(null);
  protected readonly estimate = signal<Estimate | null>(null);
  protected readonly saved = signal<SavedQuote | null>(null);
  protected readonly error = signal('');
  protected readonly saveError = signal('');
  protected readonly office = document.querySelector<HTMLMetaElement>('meta[name="cargo-app-origin"]')?.content;

  constructor() {
    this.form.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => {
      this.estimate.set(null);
      this.saved.set(null);
      this.error.set('');
      this.saveError.set('');
    });
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((params) => {
      const service = SERVICES.find(({ id }) => id === params.get('service'));
      this.initialTruckId.set(!service && params.get('mode') === 'truck' ? params.get('truckSize') ?? '' : '');
      if (!service) {
        if (params.get('mode') === 'truck') {
          if (this.mode() !== 'truck') this.changeMode('truck');
          if (this.truckMethod() !== 'route') this.changeTruckMethod('route');
        }
        return;
      }
      this.changeMode(service.mode);
      if (service.mode === 'truck') this.changeTruckMethod('published');
      const lane = CATALOG[service.id].find(({ id }) => id === params.get('lane'));
      this.form.patchValue({ serviceId: service.id, laneId: lane?.id ?? '' });
    });
  }

  protected changeMode(mode: Mode): void {
    this.mode.set(mode);
    if (mode === 'truck') this.truckMethod.set('route');
    this.diesel.set(null);
    this.form.reset({
      ...blankQuote, customer: this.form.controls.customer.value,
      ...quoteDetails(this.form.getRawValue()),
      serviceId: this.services()[0].id, laneId: '',
    });
  }

  protected changeTruckMethod(method: 'route' | 'published'): void {
    this.truckMethod.set(method);
    this.acceptRouteQuote(null);
    this.error.set('');
  }

  protected acceptRouteQuote(estimate: Estimate | null): void {
    this.estimate.set(estimate);
    this.saved.set(null);
    this.saveError.set('');
  }

  protected changeService(id: string): void {
    const service = this.services().find((option) => option.id === id);
    if (!service) return;
    this.diesel.set(null);
    this.form.patchValue({
      serviceId: id, laneId: '', quantity: null, fuelPercent: null, fuelAnnexDiesel: null, pickup: false, delivery: false,
      direction: service.inbound ? this.direction() : 'outbound',
    });
  }

  protected updateDiesel(value: number): void {
    this.diesel.set(Number.isFinite(value) ? value : null);
  }

  protected applyTier(): void {
    const lane = this.lane();
    const diesel = this.diesel();
    if (!lane || diesel === null) {
      this.error.set('Choose a route and enter the current diesel price.');
      return;
    }
    const percent = fuelTier(this.service(), lane, diesel);
    if (percent === null) {
      this.error.set('No published Annex A tier applies to this route or diesel price. Enter the verified percentage directly.');
      return;
    }
    this.form.patchValue({ fuelPercent: percent, fuelAnnexDiesel: diesel });
  }

  protected clearAnnex(clearRate = false): void {
    if (this.form.controls.fuelAnnexDiesel.value === null) return;
    this.form.patchValue(clearRate ? { fuelAnnexDiesel: null, fuelPercent: null } : { fuelAnnexDiesel: null });
  }

  protected calculate(): void {
    const lane = this.lane();
    this.saved.set(null);
    this.saveError.set('');
    this.error.set('');
    if (!lane) {
      this.error.set('Choose a published route.');
      return;
    }
    try {
      this.estimate.set(calculateEstimate(this.service(), lane, this.form.getRawValue()));
    } catch (error) {
      this.estimate.set(null);
      this.error.set(error instanceof Error ? error.message : 'Could not calculate the estimate.');
    }
  }

  protected save(provisionalRates: boolean): void {
    const estimate = this.estimate();
    if (!estimate || this.saved()) return;
    try {
      this.saved.set(this.store.add(provisionalRates ? { ...estimate, provisionalRates } : estimate));
      this.saveError.set('');
    } catch {
      this.saveError.set('This browser could not save the quotation. You can still print or save it as a PDF.');
    }
  }

  protected print(): void {
    window.print();
  }
}
