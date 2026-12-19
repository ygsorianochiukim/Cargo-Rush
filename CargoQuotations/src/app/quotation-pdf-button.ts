import { DOCUMENT } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { Estimate, quotationTruck, SavedQuote } from '../../../shared/quotations/estimate';
import { portalApiOrigin } from './portal-api-origin';

@Component({
  selector: 'app-quotation-pdf-button',
  changeDetection: ChangeDetectionStrategy.OnPush,
  styles: ':host { display: contents; }',
  template: `
    <button type="button" class="button secondary" [disabled]="busy()" (click)="download()">
      {{ busy() ? 'Preparing PDF…' : 'Download PDF' }}
    </button>
    @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
  `,
})
export class QuotationPdfButton {
  readonly estimate = input.required<Estimate>();
  readonly saved = input<SavedQuote | null>(null);
  readonly provisionalRates = input(false);

  private readonly http = inject(HttpClient);
  private readonly document = inject(DOCUMENT);
  private readonly origin = portalApiOrigin(this.document);
  protected readonly busy = signal(false);
  protected readonly error = signal('');

  protected async download(): Promise<void> {
    if (this.busy()) return;
    const estimate = this.estimate();
    const saved = this.saved();
    const details = estimate.details;
    const routePricing = estimate.routePricing;
    this.busy.set(true);
    this.error.set('');

    try {
      if (!this.origin) throw new Error('Missing Cargo API origin');
      const response = await firstValueFrom(this.http.post(`${this.origin}/api/v1/quotations/document.pdf`, {
        mode: estimate.mode,
        saved_id: saved?.id,
        saved_at: saved?.date,
        customer: estimate.customer,
        contact: details?.contact,
        service: estimate.service,
        route: estimate.route,
        shipment: estimate.shipment,
        truck_name: quotationTruck(estimate),
        truck_size_id: estimate.truckSizeId,
        provisional_rates: this.provisionalRates(),
        cargo: details?.cargo,
        pickup: details?.pickupAddress,
        delivery: details?.deliveryAddress,
        valid_until: details?.validUntil,
        lead_time: estimate.leadTime,
        resolution: details?.resolution,
        rate_source: estimate.rateSource,
        vat_source: estimate.vatSource,
        lines: estimate.lines.map(({ label, amount, basis, source }) => ({ label, cents: Math.round(amount * 100), basis, source })),
        vat_cents: Math.round(estimate.vat * 100),
        notes: estimate.notes,
        dropoffs: estimate.routeStops,
        route_metres: estimate.routeMetres,
        route_leg_metres: estimate.routeLegMetres,
        route_source: estimate.routeSource,
        route_pricing: routePricing && routePricing.basis !== 'weight' ? {
          basis: routePricing.basis, per_km_cents: routePricing.perKmCents, included_metres: routePricing.includedMetres,
        } : routePricing,
        route_pins: estimate.routePins,
      }, { responseType: 'blob', observe: 'response' }));
      if (!response.body || response.body.type !== 'application/pdf') throw new Error('Missing PDF response');
      const filename = response.headers.get('Content-Disposition')?.match(/filename="?([\w.-]+\.pdf)"?/i)?.[1];
      const url = URL.createObjectURL(response.body);
      const link = this.document.createElement('a');
      link.href = url;
      link.download = filename ?? 'quotation.pdf';
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
      this.error.set('Could not download the quotation PDF. You can still use Print.');
    } finally {
      this.busy.set(false);
    }
  }
}
