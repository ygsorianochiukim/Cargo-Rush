import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';

import { LEAD_REFRESH_SECONDS } from './lead-monitor';

@Component({
  selector: 'app-lead-monitor-status',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe],
  template: `
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-cr-ink-muted">
      @if (failed()) {
        <span role="status" class="text-cr-red">Refresh failed. Showing the last update.</span>
      } @else {
        <span>Auto-refresh every {{ interval }} seconds</span>
      }
      <span>Last checked {{ checkedAt() | date: 'h:mm:ss a' : '+0800' }} PHT</span>
      <button
        type="button"
        class="font-semibold text-cr-blue hover:underline"
        (click)="refresh.emit()"
      >
        Refresh now
      </button>
    </div>
  `,
})
export class LeadMonitorStatus {
  readonly checkedAt = input.required<Date>();
  readonly failed = input.required<boolean>();
  readonly refresh = output<void>();
  protected readonly interval = LEAD_REFRESH_SECONDS;
}
