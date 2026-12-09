import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import { Icon } from '../../shared/icon';
import { LEAD_REFRESH_SECONDS } from './lead-monitor';

@Component({
  selector: 'app-marketing-report-header',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, Icon],
  template: `
    <section class="report-banner">
      <div class="report-title">
        <app-icon name="trend" [size]="23" class="report-mark" />
        <div class="min-w-0">
          <h2>{{ heading() }}</h2>
          <p>
            @if (firstDate() && lastDate()) {
              <span
                >{{ firstDate() | date: 'MMM d' }} – {{ lastDate() | date: 'MMM d, y' }} PHT</span
              >
            }
            @if (checkedAt(); as updated) {
              <span>Updated {{ updated | date: 'h:mm a' : '+0800' }} PHT</span>
            }
          </p>
        </div>
      </div>
      <div class="report-actions">
        <ng-content />
        <button class="report-action" type="button" (click)="refresh.emit()">Refresh now</button>
      </div>
      <div class="report-filter">
        <div class="range-selector" role="group" aria-label="Dashboard date range">
          @for (range of [7, 30, 90]; track range) {
            <button
              type="button"
              [attr.aria-pressed]="days() === range"
              (click)="daysChange.emit(range)"
            >
              {{ range }} days
            </button>
          }
        </div>
        <p>Auto-refreshes every {{ interval }} seconds while visible</p>
      </div>
    </section>
  `,
  styleUrl: './marketing-report-header.css',
})
export class MarketingReportHeader {
  readonly heading = input.required<string>();
  readonly days = input.required<number>();
  readonly firstDate = input<string | null>();
  readonly lastDate = input<string | null>();
  readonly checkedAt = input<Date | null>();
  readonly daysChange = output<number>();
  readonly refresh = output<void>();
  protected readonly interval = LEAD_REFRESH_SECONDS;
}
