import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { money } from '../../../shared/quotations/estimate';
import { EstimateSheet } from './estimate-sheet';
import { QuotationPdfButton } from './quotation-pdf-button';
import { QuoteStore } from './quote-store';

@Component({
  selector: 'app-saved-quotes',
  imports: [DatePipe, EstimateSheet, QuotationPdfButton, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="page-heading no-print">
      <div><h1>Saved quotations</h1><p>Estimates saved in this browser.</p></div>
      <a routerLink="/quotations" class="button primary">New quotation</a>
    </div>
    <div class="builder-grid">
      <section class="card panel no-print" aria-label="Saved quotation list">
        @if (quotes().length) {
          <ul class="saved-list">
            @for (quote of quotes(); track quote.id) {
              <li>
                <button type="button" class="saved-row" [class.selected]="active()?.id === quote.id"
                  [attr.aria-pressed]="active()?.id === quote.id" (click)="selected.set(quote.id)">
                  <strong>{{ quote.estimate.route }}</strong>
                  <span>{{ currency.format(quote.estimate.total) }}</span>
                  <span class="muted">{{ quote.estimate.customer || quote.estimate.service }}</span>
                  <time class="muted" [attr.datetime]="quote.date">{{ quote.date | date:'mediumDate' }}</time>
                </button>
              </li>
            }
          </ul>
        } @else {
          <div class="empty"><p>Saved estimates will appear here.</p></div>
        }
      </section>
      @if (active(); as quote) {
        <section class="card panel estimate-panel" aria-label="Selected quotation">
          <div class="print-sheet"><app-estimate-sheet #quoteSheet [estimate]="quote.estimate" [saved]="quote" /></div>
          <div class="form-actions no-print">
            <app-quotation-pdf-button [estimate]="quote.estimate" [saved]="quote" [provisionalRates]="quoteSheet.provisionalRates()" />
            <button type="button" class="button secondary" [disabled]="!quoteSheet.chargeSchedule()?.readyToPrint()" (click)="print()">Print</button>
            <button type="button" class="button secondary" (click)="remove(quote.id)">Remove</button>
          </div>
          @if (error()) { <p role="alert" class="error no-print">{{ error() }}</p> }
        </section>
      }
    </div>
  `,
})
export class SavedQuotes {
  private readonly store = inject(QuoteStore);
  protected readonly currency = money;
  protected readonly selected = signal<string | null>(null);
  protected readonly error = signal('');
  protected readonly quotes = this.store.saved;
  protected readonly active = computed(() => this.quotes().find(({ id }) => id === this.selected()) ?? this.quotes().at(0));

  protected print(): void {
    window.print();
  }

  protected remove(id: string): void {
    if (!window.confirm('Remove this saved quotation from this browser?')) return;
    try {
      this.store.remove(id);
      this.error.set('');
    } catch {
      this.error.set('This browser could not remove the saved quotation.');
    }
  }
}
