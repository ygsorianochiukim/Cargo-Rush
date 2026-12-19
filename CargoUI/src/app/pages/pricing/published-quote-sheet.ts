import { ChangeDetectionStrategy, Component, input, viewChild } from '@angular/core';
import estimateTerms from '../../../../../CargoApi/resources/data/estimate-terms.json';
import { FreightChargeSchedule } from './freight-charge-schedule';

import { Estimate, money, quotationFacts, quotationTruck } from '../../../../../shared/quotations/estimate';
import { QuotationResolution } from '../../services/pricing/published-pricing.service';

@Component({
  selector: 'app-published-quote-sheet',
  imports: [FreightChargeSchedule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  styles: `
    @media print {
      dt, dd { break-inside: avoid; }
      h3 { break-after: avoid; }
    }
  `,
  template: `
    @let quote = estimate();
    @if (record(); as issued) {
      <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-cr-ink-muted">Quotation resolution</p>
      <p class="mb-1 text-lg font-semibold">{{ issued.number }}</p>
      <p class="mb-3 text-sm text-cr-ink-muted">Issued {{ issued.date }}</p>
    }
    <h3 class="text-base font-semibold">{{ quote.route }}</h3>
    <p class="text-sm text-cr-ink-muted">{{ quote.service }} · {{ quote.shipment }}</p>
    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
      @for (fact of facts(quote); track fact.label) {
        <dt class="font-semibold">{{ fact.label }}</dt>
        <dd class="min-w-0 wrap-break-word whitespace-pre-wrap">{{ fact.value }}</dd>
      }
    </dl>
    <dl class="my-3 space-y-2 text-sm">
      @for (line of quote.lines; track $index) {
        <div class="flex justify-between gap-3">
          <dt class="min-w-0 wrap-break-word">
            {{ line.label }}
            <span class="block text-xs text-cr-ink-muted">{{ line.basis }}</span>
            <span class="block text-xs text-cr-ink-muted">{{ line.source }}</span>
          </dt>
          <dd class="cr-num text-right">{{ currency.format(line.amount) }}</dd>
        </div>
      }
      <div class="flex justify-between gap-3 border-t border-cr-line pt-2">
        <dt>Subtotal</dt><dd class="cr-num">{{ currency.format(quote.subtotal) }}</dd>
      </div>
      <div class="flex justify-between gap-3">
        <dt>VAT (12%) <span class="block text-xs text-cr-ink-muted">{{ quote.vatSource }}</span></dt>
        <dd class="cr-num">{{ currency.format(quote.vat) }}</dd>
      </div>
      <div class="flex justify-between gap-3 rounded-control bg-cr-tint px-3 py-2 font-semibold text-cr-blue">
        <dt>Estimated total</dt><dd class="cr-num">{{ currency.format(quote.total) }}</dd>
      </div>
    </dl>
    <p class="text-sm text-cr-ink-muted">{{ quote.rateSource }}</p>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-cr-ink-muted">
      @for (note of quote.notes; track note) { <li>{{ note }}</li> }
    </ul>
    @if (!record()) {
      <div class="mt-2 space-y-1 text-sm text-cr-ink-muted">
        <p>{{ terms.pricing }}</p>
      </div>
    }
    <app-freight-charge-schedule [mode]="quote.mode" [truckName]="quotationTruck(quote)" [truckSizeId]="quote.truckSizeId" />
    @if (quote.details?.resolution; as resolution) {
      <h3 class="mt-4 text-sm font-semibold">{{ record() ? 'Resolution' : 'Resolution draft' }}</h3>
      <p class="mt-1 wrap-break-word whitespace-pre-wrap text-sm">{{ resolution }}</p>
    }
  `,
})
export class PublishedQuoteSheet {
  readonly estimate = input.required<Estimate>();
  readonly record = input<QuotationResolution | null>(null);
  readonly chargeSchedule = viewChild(FreightChargeSchedule);
  protected readonly currency = money;
  protected readonly facts = quotationFacts;
  protected readonly quotationTruck = quotationTruck;
  protected readonly terms = estimateTerms;
}
