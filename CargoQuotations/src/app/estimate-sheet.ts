import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { DatePipe } from '@angular/common';
import { Estimate, money, quotationFacts, SavedQuote } from '../../../shared/quotations/estimate';

@Component({
  selector: 'app-estimate-sheet',
  imports: [DatePipe],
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
    @for (fact of facts(quote); track fact.label) {
      <p class="quote-fact"><strong>{{ fact.label }}</strong> {{ fact.value }}</p>
    }
    @if (quote.routeStops; as stops) {
      <h3 class="resolution-heading">Drop-off order</h3>
      <ol class="estimate-notes">
        @for (stop of stops; track $index) { <li>{{ stop }}</li> }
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
    <p class="muted">Subject to route availability, rate confirmation and any applicable accessorial charges.</p>
    @if (quote.details?.resolution; as resolution) {
      <h3 class="resolution-heading">Resolution draft</h3>
      <p class="quote-fact">{{ resolution }}</p>
    }
  `,
})
export class EstimateSheet {
  readonly estimate = input.required<Estimate>();
  readonly saved = input<SavedQuote | null>(null);
  protected readonly currency = money;
  protected readonly facts = quotationFacts;
}
