import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, of, startWith, switchMap } from 'rxjs';

import { PublishedPricingService } from '../../services/pricing/published-pricing.service';
import { Card } from '../../shared/card';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { PublishedQuoteSheet } from './published-quote-sheet';

@Component({
  selector: 'app-quotation-resolutions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, PublishedQuoteSheet, SkeletonRows],
  template: `
    <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.35fr)] print:block">
      <app-card class="cr-no-print" heading="Quotation resolutions" icon="clipboard">
        @if (list() === false) {
          <app-error-state message="Could not load quotation resolutions." (retry)="refresh()" />
        } @else if (list(); as result) {
          @if (result.rows.length) {
            <ul class="space-y-2">
              @for (entry of result.rows; track entry.id) {
                <li>
                  <button type="button" (click)="selected.set(entry.id)" [attr.aria-pressed]="active()?.id === entry.id"
                    class="w-full rounded-control border border-cr-line p-3 text-left hover:bg-cr-tint aria-pressed:border-cr-blue aria-pressed:bg-cr-tint">
                    <span class="block text-sm font-semibold">{{ entry.number }}</span>
                    <span class="block text-sm text-cr-ink-muted">{{ entry.estimate.route }} · {{ entry.estimate.service }}</span>
                  </button>
                </li>
              }
            </ul>
            @if (result.last_page > 1) {
              <div class="mt-3 flex items-center justify-between gap-2 text-sm">
                <button type="button" class="font-semibold text-cr-blue disabled:opacity-40" [disabled]="result.page <= 1"
                  (click)="goTo(result.page - 1)">Previous</button>
                <span>Page {{ result.page }} of {{ result.last_page }}</span>
                <button type="button" class="font-semibold text-cr-blue disabled:opacity-40" [disabled]="result.page >= result.last_page"
                  (click)="goTo(result.page + 1)">Next</button>
              </div>
            }
          } @else {
            <p class="text-sm text-cr-ink-muted">Recorded resolutions will appear here.</p>
          }
        } @else {
          <app-skeleton-rows [count]="3" />
        }
      </app-card>

      @if (active(); as record) {
        <app-card heading="Recorded quotation" icon="tag">
          <app-published-quote-sheet #quoteSheet [estimate]="record.estimate" [record]="record" />
          <button type="button" [disabled]="!quoteSheet.chargeSchedule()?.readyToPrint()" (click)="print()"
            class="cr-no-print mt-4 rounded-control border border-cr-line px-3 py-2 text-sm font-semibold hover:bg-cr-tint">Print / PDF</button>
        </app-card>
      }
    </div>
  `,
})
export class QuotationResolutions {
  private readonly api = inject(PublishedPricingService);
  private readonly query = signal({ page: 1 });
  protected readonly selected = signal<string | null>(null);
  protected readonly list = toSignal(toObservable(this.query).pipe(
    switchMap(({ page }) => this.api.resolutions(page).pipe(startWith(null), catchError(() => of(false as const)))),
  ), { initialValue: null });
  protected readonly active = computed(() => {
    const list = this.list();
    if (!list) return null;
    return list.rows.find(({ id }) => id === this.selected()) ?? list.rows.at(0) ?? null;
  });

  protected goTo(page: number): void {
    this.selected.set(null);
    this.query.set({ page });
  }

  protected refresh(): void {
    this.query.update(({ page }) => ({ page }));
  }

  protected print(): void {
    window.print();
  }
}
