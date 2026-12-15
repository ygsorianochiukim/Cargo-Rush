import { ChangeDetectionStrategy, Component, computed, input, linkedSignal } from '@angular/core';

import { AssetActivityDay } from '../../models/asset/asset.model';

type Movement = Omit<AssetActivityDay, 'date'>;

interface ActivityBar extends AssetActivityDay {
  label: string;
  description: string;
  total: number;
}

const SERIES = [
  { key: 'issued', label: 'Issued', color: 'bg-cr-blue' },
  { key: 'transferred', label: 'Transferred', color: 'bg-cr-success' },
  { key: 'returned', label: 'Returned', color: 'bg-cr-warning' },
] as const;

const emptyCounts = (): Movement => ({ issued: 0, transferred: 0, returned: 0 });
const total = (counts: Movement): number => counts.issued + counts.transferred + counts.returned;

@Component({
  selector: 'app-asset-activity-chart',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (periods(); as chart) {
      @if (chart.bars.length) {
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <p class="text-sm font-semibold">{{ chart.label }}</p>
          <p class="text-xs text-cr-ink-muted">Select a bar to see its breakdown.</p>
        </div>

        <div class="overflow-x-auto pb-2">
          <div class="flex w-max min-w-full gap-1" role="group" [attr.aria-label]="chart.label">
            @for (bar of chart.bars; track bar.date) {
              <button
                type="button"
                class="flex min-w-14 flex-1 flex-col rounded-control px-1 py-1 text-xs hover:bg-cr-tint focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-cr-blue"
                [class.bg-cr-tint]="selected() === bar"
                [attr.aria-pressed]="selected() === bar"
                [attr.aria-label]="bar.description"
                (click)="selected.set(selected() === bar ? null : bar)"
              >
                <span class="flex h-36 w-full flex-col justify-end border-b border-cr-line" aria-hidden="true">
                  <span class="cr-num mb-1 text-center font-semibold">{{ bar.total }}</span>
                  @for (item of series; track item.key) {
                    <span
                      class="mx-auto w-full max-w-12"
                      [class]="item.color"
                      [style.height.%]="(bar[item.key] / chart.peak) * 80"
                    ></span>
                  }
                </span>
                <span class="mt-1.5 w-full text-center whitespace-nowrap text-cr-ink-muted">{{ bar.label }}</span>
              </button>
            }
          </div>
        </div>

        <div class="mt-3 border-t border-cr-line pt-3" aria-live="polite">
          <p class="mb-2 text-sm font-semibold">{{ selected()?.label ?? 'All matching records' }}</p>
          <dl class="grid grid-cols-3 gap-2">
            @for (item of series; track item.key) {
              <div class="rounded-control bg-cr-tint px-2 py-2 sm:px-3">
                <dt class="flex items-center gap-1.5 text-xs text-cr-ink-muted">
                  <span class="size-2 shrink-0 rounded-full" [class]="item.color" aria-hidden="true"></span>
                  {{ item.label }}
                </dt>
                <dd class="cr-num mt-1 text-base font-semibold">
                  {{ (selected() ?? totals())[item.key] }}
                </dd>
              </div>
            }
          </dl>
        </div>
      } @else {
        <p class="text-sm text-cr-ink-muted">No asset movements match these filters.</p>
      }
    }
  `,
})
export class AssetActivityChart {
  readonly activity = input.required<AssetActivityDay[]>();

  protected readonly series = SERIES;
  protected readonly totals = computed(() => this.activity().reduce((sum, day) => ({
    issued: sum.issued + day.issued,
    transferred: sum.transferred + day.transferred,
    returned: sum.returned + day.returned,
  }), emptyCounts()));

  protected readonly periods = computed(() => {
    const activity = this.activity();
    const first = activity[0]?.date;
    const last = activity.at(-1)?.date;
    if (!first || !last) return { label: '', bars: [], peak: 1 };

    const start = new Date(first);
    const end = new Date(last);
    const months = (end.getUTCFullYear() - start.getUTCFullYear()) * 12
      + end.getUTCMonth() - start.getUTCMonth();
    const daily = (end.getTime() - start.getTime()) / 86_400_000 < 31;
    const yearly = !daily && months >= 24;
    const keyLength = daily ? 10 : yearly ? 4 : 7;
    const format = new Intl.DateTimeFormat(undefined, {
      timeZone: 'UTC',
      month: yearly ? undefined : 'short',
      day: daily ? 'numeric' : undefined,
      year: daily ? undefined : yearly ? 'numeric' : '2-digit',
    });

    const counts = new Map<string, Movement>();
    for (const day of activity) {
      const key = day.date.slice(0, keyLength);
      const group = counts.get(key) ?? emptyCounts();
      for (const { key: movement } of SERIES) group[movement] += day[movement];
      counts.set(key, group);
    }

    if (!daily) start.setUTCDate(1);
    if (yearly) start.setUTCMonth(0);

    const bars: ActivityBar[] = [];
    while (start <= end) {
      const date = start.toISOString().slice(0, keyLength);
      const movement = counts.get(date) ?? emptyCounts();
      const label = format.format(start);
      const description = `${label}. ${SERIES.map(({ key, label }) => `${label} ${movement[key]}`).join(', ')}`;
      bars.push({ date, label, description, ...movement, total: total(movement) });

      if (daily) start.setUTCDate(start.getUTCDate() + 1);
      else if (yearly) start.setUTCFullYear(start.getUTCFullYear() + 1);
      else start.setUTCMonth(start.getUTCMonth() + 1);
    }

    return {
      label: daily ? 'Daily movements' : yearly ? 'Yearly movements' : 'Monthly movements',
      bars,
      peak: Math.max(1, ...bars.map((bar) => bar.total)),
    };
  });

  protected readonly selected = linkedSignal({
    source: this.periods,
    computation: (): ActivityBar | null => null,
  });
}
