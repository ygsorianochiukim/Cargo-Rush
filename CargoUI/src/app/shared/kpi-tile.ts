import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

import { Kpi } from '../models/dashboard/dashboard.model';

@Component({
  selector: 'app-kpi-tile',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div
      class="group rounded-card bg-cr-surface p-4 shadow-card ring-1 ring-cr-line/60 transition-shadow hover:shadow-panel">
      <p class="flex items-center gap-2 text-sm font-medium">
        <span class="size-2 rounded-full bg-cr-violet" aria-hidden="true"></span>
        {{ kpi().label }}
      </p>
      <div class="mt-2 flex items-baseline gap-2">
        <span class="cr-num text-[28px] leading-none font-semibold">{{ kpi().value }}</span>
        @if (kpi().delta !== null) {
          <span
            class="cr-num inline-flex items-center gap-0.5 text-[12px] font-semibold"
            [class]="good() ? 'text-cr-success' : 'text-cr-red'"
            [attr.aria-label]="deltaLabel()">
            <span aria-hidden="true">{{ rising() ? '▲' : '▼' }}</span>
            {{ rising() ? '+' : '' }}{{ kpi().delta }}%
          </span>
        }
      </div>
      @if (percentage() !== null) {
        <div tabindex="0" class="dash-meter mt-3 h-2 rounded-full bg-cr-tint"
          [attr.aria-label]="kpi().label + ' ' + kpi().value">
          <span class="dash-tip" role="tooltip">{{ kpi().label }} <strong>{{ kpi().value }}</strong></span>
          <div class="h-full rounded-full bg-cr-mint" [style.width.%]="percentage()"></div>
        </div>
      }
      @if (kpi().delta !== null) {
        <p class="mt-1 text-[12px] text-cr-ink-muted">vs. previous 7 days</p>
      }
    </div>
  `,
})
export class KpiTile {
  readonly kpi = input.required<Kpi>();

  protected readonly percentage = computed(() => {
    const value = this.kpi().value;
    return value.endsWith('%') ? Math.min(100, Math.max(0, parseFloat(value))) : null;
  });
  protected readonly rising = computed(() => (this.kpi().delta ?? 0) >= 0);

  protected readonly good = computed(() =>
    this.kpi().higher_is_better ? this.rising() : !this.rising(),
  );

  protected readonly deltaLabel = computed(() => {
    const d = this.kpi().delta ?? 0;
    return `${this.rising() ? 'up' : 'down'} ${Math.abs(d)} percent versus previous 7 days`;
  });
}
