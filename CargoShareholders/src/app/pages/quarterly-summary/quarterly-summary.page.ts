import { CurrencyPipe, DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import type { ReportRange } from '../../shared/report-period-picker';

interface QuarterSummary {
  quarter: number;
  range: ReportRange;
  in_progress: boolean;
  revenue_cents: number;
  expenses_cents: number;
  receivables_cents: number;
  net_income_cents: number;
}

interface QuarterlySummary {
  year: number;
  current_year: number;
  quarters: QuarterSummary[];
}

@Component({
  selector: 'app-quarterly-summary',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, CurrencyPipe, DatePipe, FormsModule, RouterLink],
  templateUrl: './quarterly-summary.page.html',
  styleUrl: '../../shared/report-controls.css',
})
export class QuarterlySummaryPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private requestedYear?: number;

  protected readonly report = signal<QuarterlySummary | null>(null);
  protected readonly year = signal<number | null>(null);
  protected readonly loading = signal(false);
  protected readonly loadFailed = signal(false);

  constructor() {
    this.load();
  }

  protected applyYear(): void {
    const year = this.year();
    if (year !== null) this.load(year);
  }

  protected retry(): void {
    this.load(this.requestedYear);
  }

  private load(year?: number): void {
    if (this.loading()) return;
    this.requestedYear = year;
    this.loading.set(true);
    this.loadFailed.set(false);
    this.api
      .get<QuarterlySummary>('shareholders/quarterly-summary', { year })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (report) => {
          this.report.set(report);
          this.year.set(report.year);
        },
        error: () => this.loadFailed.set(true),
      });
  }
}
