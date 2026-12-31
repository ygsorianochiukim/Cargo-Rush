import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { finalize } from 'rxjs';

import { DailyFundDelivery, DailyFundPeriod, DailyFundPreview } from '../models/assistant/assistant.model';
import { AssistantService } from '../services/assistant/assistant.service';

@Component({
  selector: 'app-daily-fund-run',
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './daily-fund-run.html',
})
export class DailyFundRun {
  private readonly api = inject(AssistantService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly period = signal<DailyFundPeriod>('today');
  protected readonly busy = signal(false);
  protected readonly preview = signal<DailyFundPreview | null>(null);
  protected readonly report = computed(() => this.preview()?.lines.join('\n').replaceAll('**', ''));
  protected readonly delivery = signal<DailyFundDelivery | null>(null);
  protected readonly error = signal('');

  protected reset(period = this.period()): void {
    if (this.busy()) return;
    this.period.set(period);
    this.preview.set(null);
    this.delivery.set(null);
    this.error.set('');
  }

  protected run(): void {
    if (this.busy()) return;
    this.reset();
    this.busy.set(true);
    this.api.previewDailyFunds(this.period()).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.busy.set(false)),
    ).subscribe({
      next: result => this.preview.set(result),
      error: err => this.fail(err, 'Could not prepare the preview. Please try again.'),
    });
  }

  protected send(): void {
    const preview = this.preview();
    if (!preview || this.busy()) return;
    this.busy.set(true);
    this.api.sendDailyFunds(this.period(), preview.preview_key, preview.email_ready ? preview.email : null).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.busy.set(false)),
    ).subscribe({
      next: result => {
        this.preview.set(null);
        this.delivery.set(result);
      },
      error: err => this.fail(err, 'Delivery is unconfirmed. Check Discord and email before retrying.'),
    });
  }

  private fail(err: unknown, fallback: string): void {
    this.preview.set(null);
    this.error.set(err instanceof HttpErrorResponse && err.error?.message || fallback);
  }
}
