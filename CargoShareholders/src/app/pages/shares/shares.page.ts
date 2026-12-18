import { CurrencyPipe, DatePipe, DecimalPipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import {
  afterNextRender, ChangeDetectionStrategy, Component, computed, DestroyRef, ElementRef, inject,
  Injector, signal, viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize, Observable } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { ShareAvailability, SharePurchase, SharesReport } from './shares.model';

const endpoint = 'shareholders/shares';

@Component({
  selector: 'app-shares',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, CurrencyPipe, DatePipe, DecimalPipe, FormsModule, RouterLink],
  templateUrl: './shares.page.html',
  styleUrl: '../../shared/report-controls.css',
})
export class SharesPage {
  private readonly api = inject(ApiService);
  private readonly identity = inject(IdentityService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly injector = inject(Injector);
  private readonly paymentInput = viewChild<ElementRef<HTMLInputElement>>('paymentInput');
  private request?: { shares: number; unit_price_cents: number; request_key: string };

  protected readonly canManage = computed(() => this.identity.can('company.manage'));
  protected readonly report = signal<SharesReport | null>(null);
  protected readonly loading = signal(false);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly actionError = signal('');
  protected readonly notice = signal('');
  protected readonly editingOffer = signal(false);
  protected readonly selected = signal<SharePurchase | null>(null);
  protected readonly quantity = signal<number | null>(null);
  protected readonly purchaseTotal = computed(() => (this.quantity() ?? 0) * (this.report()?.availability.unit_price_cents ?? 0));
  protected authorizedShares: number | null = null;
  protected price: number | null = null;
  protected paymentReference = '';
  protected received: number | null = null;

  constructor() {
    this.load();
  }

  protected load(page = this.report()?.page ?? 1): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.error.set('');
    this.api.get<SharesReport>(endpoint, { page }).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.loading.set(false)),
    ).subscribe({
      next: (report) => this.report.set(report),
      error: () => this.error.set('Could not load shares. Try again.'),
    });
  }

  protected editOffer(offer: ShareAvailability): void {
    this.authorizedShares = offer.authorized_shares;
    this.price = offer.unit_price_cents === null ? null : offer.unit_price_cents / 100;
    this.actionError.set('');
    this.editingOffer.set(true);
  }

  protected saveOffer(): void {
    if (this.authorizedShares === null || this.price === null) return;
    this.submit(
      this.api.put(`${endpoint}/offer`, {
        authorized_shares: this.authorizedShares,
        unit_price_cents: Math.round(this.price * 100),
      }),
      'Share offer saved.',
      () => this.editingOffer.set(false),
    );
  }

  protected requestPurchase(): void {
    const shares = this.quantity();
    const offer = this.report()?.availability;
    if (shares === null || !Number.isInteger(shares) || shares < 1 || !offer?.unit_price_cents ||
        shares > offer.available_shares || shares > 1_000_000 || this.busy() || this.loading()) return;

    if (this.request?.shares !== shares || this.request?.unit_price_cents !== offer.unit_price_cents) {
      this.request = { shares, unit_price_cents: offer.unit_price_cents, request_key: crypto.randomUUID() };
    }
    this.submit(
      this.api.post(`${endpoint}/purchases`, this.request),
      'Purchase requested. It will appear as completed after the company confirms payment.',
      () => {
        this.request = undefined;
        this.quantity.set(null);
      },
    );
  }

  protected review(purchase: SharePurchase): void {
    this.selected.set(purchase);
    this.paymentReference = '';
    this.received = null;
    this.actionError.set('');
    afterNextRender(() => this.paymentInput()?.nativeElement.focus(), { injector: this.injector });
  }

  protected decide(status: 'completed' | 'rejected'): void {
    const purchase = this.selected();
    if (!purchase) return;
    const reference = this.paymentReference.trim();
    const cents = Math.round((this.received ?? 0) * 100);
    if (status === 'completed' && (!reference || cents !== purchase.total_cents)) return;

    this.submit(
      this.api.patch(`${endpoint}/purchases/${purchase.id}`, {
        status,
        ...(status === 'completed' ? { payment_reference: reference, received_cents: cents } : {}),
      }),
      status === 'completed' ? 'Purchase completed. The share certificate is available in purchase history.' : 'Purchase request rejected.',
      () => this.selected.set(null),
    );
  }

  private submit(request: Observable<unknown>, message: string, reset: () => void): void {
    if (this.busy() || this.loading()) return;
    this.busy.set(true);
    this.actionError.set('');
    this.notice.set('');
    request.pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({
      next: () => {
        reset();
        this.notice.set(message);
        this.load(1);
      },
      error: (error: HttpErrorResponse) => {
        const validation: string[] | undefined = Object.values(error.error?.errors ?? {})[0] as string[] | undefined;
        this.actionError.set(validation?.[0] ?? error.error?.message ?? 'Could not save the change. Try again.');
        if (error.status === 409) this.load();
      },
    });
  }
}
