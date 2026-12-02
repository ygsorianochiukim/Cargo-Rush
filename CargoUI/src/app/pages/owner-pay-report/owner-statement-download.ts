import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { finalize } from 'rxjs';

import { OwnerCutoff } from '../../models/finance/payables.model';
import { FinanceService } from '../../services/finance/finance.service';
import { saveDownload } from '../../shared/save-file';

@Component({
  selector: 'app-owner-statement-download',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <button type="button" class="h-9 rounded-control border border-cr-line px-3 text-[13px] font-semibold hover:bg-cr-tint disabled:opacity-60"
      [disabled]="downloading()" (click)="download()">
      {{ downloading() ? 'Downloading…' : 'Download statement PDF' }}
    </button>
    @if (failed()) {
      <p role="alert" class="mt-1 text-[12px] text-cr-red">Could not download the statement. Try again.</p>
    }
  `,
})
export class OwnerStatementDownload {
  private readonly finance = inject(FinanceService);

  readonly ownerId = input.required<string>();
  readonly cutoff = input.required<OwnerCutoff>();

  protected readonly downloading = signal(false);
  protected readonly failed = signal(false);

  protected download(): void {
    const { start, end } = this.cutoff();
    this.downloading.set(true);
    this.failed.set(false);
    this.finance.ownerStatementPdf(this.ownerId(), start, end)
      .pipe(finalize(() => this.downloading.set(false)))
      .subscribe({
        next: (pdf) => saveDownload(pdf, `statement-of-account-${start}-to-${end}.pdf`),
        error: () => this.failed.set(true),
      });
  }
}
