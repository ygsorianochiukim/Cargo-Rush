import { Injectable, signal } from '@angular/core';
import { Estimate, SavedQuote } from '../../../shared/quotations/estimate';

const KEY = 'cargo-quotations.saved.v1';

@Injectable({ providedIn: 'root' })
export class QuoteStore {
  private readonly quotes = signal(this.read());
  readonly saved = this.quotes.asReadonly();

  add(estimate: Estimate): SavedQuote {
    const quote = { id: crypto.randomUUID(), date: new Date().toISOString(), estimate };
    this.write([quote, ...this.read()]);
    return quote;
  }

  remove(id: string): void {
    this.write(this.read().filter((quote) => quote.id !== id));
  }

  private read(): SavedQuote[] {
    try {
      const stored: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]');
      return Array.isArray(stored) ? stored.filter((quote): quote is SavedQuote =>
        typeof quote?.id === 'string' && typeof quote.date === 'string' &&
        Array.isArray(quote.estimate?.lines) && Array.isArray(quote.estimate?.notes)) : [];
    } catch {
      return [];
    }
  }

  private write(quotes: SavedQuote[]): void {
    localStorage.setItem(KEY, JSON.stringify(quotes));
    this.quotes.set(quotes);
  }
}
