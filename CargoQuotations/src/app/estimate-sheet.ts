import { ChangeDetectionStrategy, Component, input, linkedSignal, viewChild } from '@angular/core';
import { DatePipe, DecimalPipe } from '@angular/common';
import estimateTerms from '../../../CargoApi/resources/data/estimate-terms.json';
import { FreightChargeSchedule } from './freight-charge-schedule';
import { Estimate, money, quotationFacts, quotationTruck, SavedQuote } from '../../../shared/quotations/estimate';

@Component({
  selector: 'app-estimate-sheet',
  imports: [DatePipe, DecimalPipe, FreightChargeSchedule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let quote = estimate();
    <div class="print-only print-brand">
      <img src="brand/logo-mark.png" alt="" width="48">
      <div><strong>Cargo Rush</strong><br>Freight quotation estimate</div>
    </div>
    <div class="estimate-heading">
      <span class="pill">Estimate</span>
      @if (saved(); as record) { <span class="muted">{{ record.date | date:'mediumDate' }}</span> }
    </div>
    <h2>{{ quote.route }}</h2>
    <p class="muted">{{ quote.service }} · {{ quote.shipment }}</p>
    @if (quote.routeMetres != null) {
      <p class="quote-fact"><strong>One-way road distance</strong> {{ quote.routeMetres / 1000 | number:'1.0-3' }} km</p>
    }
    @for (fact of facts(quote); track fact.label) {
      <p class="quote-fact"><strong>{{ fact.label }}</strong> {{ fact.value }}</p>
    }
    @if (quote.routeStops; as stops) {
      <h3 class="resolution-heading">Drop-off order</h3>
      <ol class="estimate-notes">
        @for (stop of stops; track $index) {
          <li>{{ stop }}
            @if (quote.routeLegMetres?.[$index] != null) {
              <small> · {{ (quote.routeLegMetres?.[$index] ?? 0) / 1000 | number:'1.0-3' }} km from previous stop</small>
            }
          </li>
        }
      </ol>
    }
    <dl class="charges">
      @for (item of quote.lines; track $index) {
        <div>
          <dt>{{ item.label }}
            @if (item.basis) { <small class="charge-origin">{{ item.basis }}</small> }
            @if (item.source) { <small class="charge-origin">{{ item.source }}</small> }
          </dt>
          <dd>{{ currency.format(item.amount) }}</dd>
        </div>
      }
      @if (!quote.routeStops) {
        <div class="subtotal"><dt>Subtotal</dt><dd>{{ currency.format(quote.subtotal) }}</dd></div>
        <div><dt>VAT (12%) @if (quote.vatSource) { <small class="charge-origin">{{ quote.vatSource }}</small> }</dt><dd>{{ currency.format(quote.vat) }}</dd></div>
      }
      <div class="total"><dt>Estimated total</dt><dd>{{ currency.format(quote.total) }}</dd></div>
    </dl>
    <p class="muted">{{ quote.rateSource }}</p>
    @if (quote.notes.length) {
      <ul class="estimate-notes">@for (note of quote.notes; track note) { <li>{{ note }}</li> }</ul>
    }
    <p class="muted">{{ terms.pricing }}</p>
    @if (quote.mode === 'truck' && (provisionalRates() || chargeSchedule()?.hasUnsetRates())) {
      <label class="no-print provisional-option">
        <input type="checkbox" [checked]="provisionalRates()" (change)="provisionalRates.set($any($event.target).checked)" />
        Show provisional rates for this estimate only
        <small>Use the truck’s settings examples for missing fees. Saved rates and the estimated total stay unchanged.</small>
      </label>
    }
    <app-freight-charge-schedule [mode]="quote.mode" [truckName]="quotationTruck(quote)" [truckSizeId]="quote.truckSizeId"
      [routeFreight]="quote.routeStops?.length ? quote.total : undefined" [provisionalRates]="provisionalRates()" />
    @if (quote.details?.resolution; as resolution) {
      <h3 class="resolution-heading">Resolution draft</h3>
      <p class="quote-fact">{{ resolution }}</p>
    }
  `,
})
export class EstimateSheet {
  readonly estimate = input.required<Estimate>();
  readonly saved = input<SavedQuote | null>(null);
  readonly provisionalRates = linkedSignal(() => this.estimate().provisionalRates ?? false);
  readonly chargeSchedule = viewChild(FreightChargeSchedule);
  protected readonly currency = money;
  protected readonly facts = quotationFacts;
  protected readonly quotationTruck = quotationTruck;
  protected readonly terms = estimateTerms;
}
