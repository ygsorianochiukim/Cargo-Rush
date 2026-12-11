import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';

import { ApiService } from '../../services/shared/api.service';
import { SharePurchase } from './shares.model';

@Component({
  selector: 'app-share-certificate',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, DecimalPipe, RouterLink],
  host: { class: 'block h-full overflow-y-auto p-4 sm:p-8 print:h-auto print:overflow-visible print:p-0' },
  template: `
    <main class="mx-auto max-w-3xl">
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3 print:hidden">
        <a routerLink="/shareholder/shares" class="font-semibold text-cr-blue hover:underline">Back to share purchases</a>
        @if (certificate()) {
          <button class="rounded-control bg-cr-blue px-4 py-2 font-semibold text-white" type="button" (click)="print()">
            Print or save as PDF
          </button>
        }
      </div>
      @if (certificate(); as record) {
        <article class="break-inside-avoid rounded-panel border-4 border-double border-cr-blue bg-cr-surface px-6 py-10 text-center sm:p-14">
          <p class="font-semibold text-cr-blue">{{ record.company_name }}</p>
          <h1 class="mt-3 text-3xl font-semibold sm:text-4xl">Share certificate</h1>
          <p class="mt-2 break-all font-mono text-sm text-cr-ink-muted">{{ record.certificate_number }}</p>
          <p class="mt-9 text-cr-ink-muted">Issued to</p>
          <p class="mt-1 text-2xl font-semibold [overflow-wrap:anywhere]">{{ record.buyer_name }}</p>
          <dl class="mt-8 grid gap-4 border-t border-cr-line pt-6 sm:grid-cols-2">
            <div>
              <dt class="text-sm text-cr-ink-muted">Shares issued</dt>
              <dd class="cr-num text-xl font-semibold">{{ record.shares | number }}</dd>
            </div>
            <div>
              <dt class="text-sm text-cr-ink-muted">Date issued</dt>
              <dd class="text-xl font-semibold">{{ record.decided_at | date: 'MMMM d, y' : '+0800' }}</dd>
            </div>
          </dl>
        </article>
      } @else if (error()) {
        <p role="alert" class="rounded-card bg-cr-surface p-4">{{ error() }}</p>
      } @else {
        <p role="status" class="rounded-card bg-cr-surface p-4">Loading certificate…</p>
      }
    </main>
  `,
})
export class ShareCertificatePage {
  private readonly api = inject(ApiService);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly certificate = signal<SharePurchase | null>(null);
  protected readonly error = signal('');

  constructor() {
    const id = this.route.snapshot.paramMap.get('id')!;
    this.api.get<SharePurchase>(`shareholders/shares/purchases/${encodeURIComponent(id)}/certificate`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (certificate) => this.certificate.set(certificate),
        error: () => this.error.set('This certificate is unavailable. Open a completed purchase in your share history.'),
      });
  }

  protected print(): void {
    window.print();
  }
}
