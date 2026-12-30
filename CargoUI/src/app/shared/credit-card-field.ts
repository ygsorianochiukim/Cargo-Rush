import { ChangeDetectionStrategy, Component, inject, input, model } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { Subject, catchError, of, startWith, switchMap } from 'rxjs';
import { PaymentSourceService } from '../services/accounting/payment-source.service';
import { allPages } from '../services/shared/all-pages';
import { Field } from './field';

@Component({
  selector: 'app-credit-card-field',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Field],
  template: `
    @let cards = options();
    <app-field label="Credit Card" required [error]="error()">
      <select #card required [disabled]="disabled() || !cards?.length"
        [value]="value()" (change)="value.set(card.value)"
        class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm disabled:opacity-60">
        <option value="">{{ cards === undefined ? 'Loading cards…' : cards === null ? 'Unavailable' :
          cards.length ? 'Choose a credit card' : 'No active credit cards' }}</option>
        @if (value() && recordedLabel() && !hasCard(value())) {
          <option [value]="value()" selected>{{ recordedLabel() }} (recorded)</option>
        }
        @for (item of cards ?? []; track item.id) {
          <option [value]="item.id" [selected]="item.id === value()">{{ item.label }}</option>
        }
      </select>
    </app-field>
    @if (cards === null) {
      <p role="alert" class="mt-1 text-xs text-cr-red">Could not load cards.
        <button type="button" class="underline" (click)="retry.next()">Retry</button>
      </p>
    } @else if (cards?.length === 0 && !value()) {
      <p class="mt-1 text-xs text-cr-ink-muted">Add a credit card in Wallets &amp; Cards, then
        <button type="button" class="text-cr-blue underline" (click)="retry.next()">refresh this list</button>.
      </p>
    }
  `,
})
export class CreditCardField {
  private readonly sources = inject(PaymentSourceService);
  readonly value = model('');
  readonly recordedLabel = input<string | null>(null);
  readonly disabled = input(false);
  readonly error = input<string | null>(null);
  protected readonly retry = new Subject<void>();
  protected readonly options = toSignal(this.retry.pipe(
    startWith(undefined),
    switchMap(() => allPages(page => this.sources.list({ ...page, kind: 'credit_card', active: 1 })).pipe(
      catchError(() => of(null)), startWith(undefined),
    )),
  ));

  protected hasCard(id: string): boolean {
    return !!this.options()?.some(card => card.id === id);
  }
}
