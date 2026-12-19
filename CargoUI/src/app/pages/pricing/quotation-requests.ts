import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { catchError, finalize, of, startWith, switchMap } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';
import { saveDownload } from '../../shared/save-file';
import { ErrorState, SkeletonRows } from '../../shared/states';

interface PriceBreakdown {
  lines: { label: string; cents: number }[];
  vat_inclusive?: boolean;
  vat_cents: number;
  total_cents: number;
}

interface SavedPricing extends PriceBreakdown {
  subtotal_cents: number;
  valid_until: string | null;
  terms: string | null;
}

interface QuoteRequest {
  id: string;
  reference: string;
  created_at: string;
  name: string | null;
  email: string | null;
  phone: string | null;
  fields: Record<string, string | null>;
  legacy_notes: string | null;
  estimate_cents: number | null;
  vat_rate_bp: number;
  initial_pricing?: PriceBreakdown | null;
  has_original_pdf?: boolean;
  online_price?: { net_cents: number; vat_cents: number } | null;
  pricing: SavedPricing | null;
  revision: number;
  sent_revision: number | null;
  sent_at: string | null;
  sent_total_cents: number | null;
  sent_email?: { subject: string; caption: string; body: string; source: 'ai' | 'template' } | null;
}

interface RequestPage {
  rows: QuoteRequest[];
  page: number;
  last_page: number;
}

interface PriceLine {
  label: string;
  amount: number | null;
}

@Component({
  selector: 'app-quotation-requests',
  imports: [Card, CurrencyPipe, DatePipe, ErrorState, FormsModule, Icon, SkeletonRows],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './quotation-requests.html',
})
export class QuotationRequests {
  readonly canManage = input.required<boolean>();

  private readonly api = inject(ApiService);
  private readonly path = 'pricing/quotation-requests';
  private readonly query = signal({ page: 1, search: '' });
  private readonly overrides = signal<Record<string, QuoteRequest>>({});
  protected readonly requests = toSignal(toObservable(this.query).pipe(
    switchMap((query) => this.api.get<RequestPage>(this.path, query).pipe(
      startWith(null), catchError(() => of(false as const)),
    )),
  ), { initialValue: null });
  protected readonly rows = computed(() => {
    const result = this.requests();
    return result ? result.rows.map((row) => this.overrides()[row.id] ?? row) : [];
  });
  protected readonly selected = signal<string | null>(null);
  protected readonly detailsOpen = signal(true);
  protected readonly active = computed(() => this.rows().find(({ id }) => id === this.selected()) ?? null);
  protected readonly fields = computed(() => Object.entries(this.active()?.fields ?? {}).filter(([, value]) => value));
  protected readonly lines = signal<PriceLine[]>([]);
  protected readonly validUntil = signal('');
  protected readonly terms = signal('');
  protected readonly dirty = signal(false);
  protected readonly busy = signal(false);
  protected readonly sending = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly total = computed(() => this.lines().reduce((total, line) => total + this.cents(line.amount), 0));
  protected readonly vat = computed(() => {
    const row = this.active();
    if (!this.dirty() && row?.pricing) return row.pricing.vat_cents;

    const gross = Math.max(0, this.total());
    const rate = row?.vat_rate_bp ?? 0;
    return gross - Math.round(gross * 10_000 / (10_000 + rate));
  });
  protected readonly subtotal = computed(() => this.total() - this.vat());
  protected readonly fieldClass = 'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm';
  protected readonly buttonClass = 'rounded-control border border-cr-line px-3 py-2 text-sm font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-45';

  protected show(row: QuoteRequest): void {
    const pricing = row.pricing ?? row.initial_pricing;
    if (this.selected() !== row.id) this.detailsOpen.set(true);
    this.selected.set(row.id);
    this.lines.set(pricing ? this.toDraftLines(pricing) : [
      { label: 'Freight', amount: (row.estimate_cents ?? 0) / 100 || null },
    ]);
    this.validUntil.set(row.pricing?.valid_until ?? '');
    this.terms.set(row.pricing?.terms ?? '');
    this.dirty.set(false);
    this.error.set('');
    this.notice.set('');
  }

  protected search(search: string): void {
    this.query.set({ page: 1, search: search.trim() });
    this.clearSelection();
  }

  protected goTo(page: number): void {
    this.query.update((query) => ({ ...query, page }));
    this.clearSelection();
  }

  protected refresh(): void {
    this.goTo(this.query().page);
  }

  protected status(row: QuoteRequest): string {
    if (row.sent_revision === row.revision) return 'Emailed';
    if (row.pricing) return row.sent_at ? 'Revised draft' : 'Draft';
    if (row.estimate_cents !== null) return 'Initial estimate';
    return 'Awaiting pricing';
  }

  protected changeLine(index: number, change: Partial<PriceLine>): void {
    this.lines.update((lines) => lines.map((line, position) => position === index ? { ...line, ...change } : line));
    this.dirty.set(true);
  }

  protected addLine(): void {
    this.lines.update((lines) => [...lines, { label: '', amount: null }]);
    this.dirty.set(true);
  }

  protected useInitialEstimate(pricing: PriceBreakdown): void {
    this.lines.set(this.toDraftLines(pricing));
    this.dirty.set(true);
  }

  protected removeLine(index: number): void {
    this.lines.update((lines) => lines.filter((_, position) => position !== index));
    this.dirty.set(true);
  }

  protected save(row: QuoteRequest): void {
    const lines = this.lines();
    if (this.busy()) return;
    if (lines.some(({ label, amount }) => !label.trim() || amount === null || !Number.isFinite(amount)) || this.total() <= 0) {
      this.error.set('Enter a description and amount for each charge. The charge total must be greater than zero.');
      return;
    }
    this.begin();
    this.api.put<QuoteRequest>(`${this.path}/${row.id}`, {
      revision: row.revision,
      lines: lines.map(({ label, amount }) => ({ label: label.trim(), cents: this.cents(amount) })),
      vat_inclusive: true,
      valid_until: this.validUntil() || null,
      terms: this.terms().trim() || null,
    }).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: (saved) => this.apply(saved, 'Pricing saved. The PDF is ready.'),
      error: (error: unknown) => this.failed(error, 'Could not save quotation pricing.'),
    });
  }

  protected download(row: QuoteRequest): void {
    if (this.busy()) return;
    this.begin();
    this.api.blobResponse(`${this.path}/${row.id}/document.pdf`).pipe(finalize(() => this.busy.set(false))).subscribe({
      next: (file) => saveDownload(file, 'quotation.pdf'),
      error: (error: unknown) => this.failed(error, 'Could not download the quotation PDF.'),
    });
  }

  protected send(row: QuoteRequest): void {
    if (this.busy() || this.dirty()) return;
    this.begin();
    this.sending.set(true);
    this.api.post<QuoteRequest>(`${this.path}/${row.id}/send`, { revision: row.revision })
      .pipe(finalize(() => {
        this.sending.set(false);
        this.busy.set(false);
      })).subscribe({
        next: (saved) => this.apply(saved, `Quotation emailed to ${saved.email}.`),
        error: (error: unknown) => this.failed(error, 'Could not email the quotation PDF.'),
      });
  }

  private apply(row: QuoteRequest, notice: string): void {
    this.overrides.update((rows) => ({ ...rows, [row.id]: row }));
    this.show(row);
    this.notice.set(notice);
  }

  private clearSelection(): void {
    this.overrides.set({});
    this.selected.set(null);
    this.error.set('');
    this.notice.set('');
  }

  private begin(): void {
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
  }

  private toDraftLines(pricing: PriceBreakdown): PriceLine[] {
    const net = pricing.total_cents - pricing.vat_cents;
    if (pricing.vat_inclusive || pricing.vat_cents === 0 || net <= 0) {
      return pricing.lines.map(({ label, cents }) => ({ label, amount: cents / 100 }));
    }

    // Allocate VAT by cumulative net so every quoted cent is preserved when reopening an older price.
    let netThroughLine = 0;
    let grossThroughLine = 0;
    return pricing.lines.map(({ label, cents }) => {
      netThroughLine += cents;
      const nextGross = Math.round(netThroughLine / net * pricing.total_cents);
      const amount = (nextGross - grossThroughLine) / 100;
      grossThroughLine = nextGross;
      return { label, amount };
    });
  }

  private cents(amount: number | null): number {
    return Math.sign(amount ?? 0) * Math.round(Math.abs(amount ?? 0) * 100 + 1e-8);
  }

  private failed(error: unknown, fallback: string): void {
    this.error.set(error instanceof HttpErrorResponse && typeof error.error?.message === 'string' ? error.error.message : fallback);
  }
}
