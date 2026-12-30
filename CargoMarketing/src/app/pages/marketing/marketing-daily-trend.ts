import { indexAt } from '../../../../../shared/dashboard/inspection';
import { DatePipe, DecimalPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, input, signal } from '@angular/core';
import { Card } from '../../shared/card';

export interface DailyMarketingCount {
  date: string;
  leads: number;
  views: number;
}

type Metric = 'leads' | 'views';
const plotWidth = 100;

@Component({
  selector: 'app-marketing-daily-trend',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe],
  templateUrl: './marketing-daily-trend.html',
  styleUrl: './marketing-daily-trend.css',
})
export class MarketingDailyTrend {
  readonly heading = input('Daily activity');
  readonly rows = input.required<DailyMarketingCount[]>();
  readonly websiteTracked = input.required<boolean>();

  private readonly chosenMetric = signal<Metric | null>(null);
  private readonly selectedDate = signal<string | null>(null);
  protected readonly metric = computed<Metric>(
    () =>
      this.chosenMetric() ??
      (this.rows().some((day) => day.leads > 0) || !this.rows().some((day) => day.views > 0)
        ? 'leads'
        : 'views'),
  );
  protected readonly label = computed(() => (this.metric() === 'leads' ? 'Leads' : 'Page views'));
  protected readonly peak = computed(() =>
    Math.max(0, ...this.rows().map((row) => row[this.metric()])),
  );
  protected readonly ticks = computed(() => {
    const step = Math.max(1, Math.ceil(this.peak() / 4));
    const intervals = Math.max(1, Math.ceil(this.peak() / step));
    return Array.from({ length: intervals + 1 }, (_, index) => (intervals - index) * step);
  });
  protected readonly plot = computed(() => {
    const rows = this.rows();
    const max = this.ticks()[0];
    const points = rows.map((row, index) => {
      const value = row[this.metric()];
      return {
        date: row.date,
        index,
        value,
        x: rows.length === 1 ? 50 : (plotWidth * index) / (rows.length - 1),
        y: 100 * (1 - value / max),
      };
    });
    const line = points.map((point) => `${point.x},${point.y}`).join(' ');
    const area = points.length > 1 ? `0,100 ${line} 100,100` : '';
    return { points, line, area };
  });
  protected readonly dateLabels = computed(() => {
    const points = this.plot().points;
    const last = points.length - 1;
    return [...new Set([0, Math.round(last / 3), Math.round((last * 2) / 3), last])]
      .map((index) => points[index])
      .filter((point) => point !== undefined);
  });

  protected readonly selected = computed(() => {
    const { points } = this.plot();
    return (
      points.find((point) => point.date === this.selectedDate()) ??
      points.find((point) => point.value === this.peak())
    );
  });

  protected readonly inspecting = signal(false);

  protected pointAt(event: PointerEvent) {
    this.inspect(indexAt(event, this.rows().length));
    this.inspecting.set(true);
  }

  protected pickMetric(metric: Metric): void {
    this.chosenMetric.set(metric);
    this.selectedDate.set(null);
  }

  protected inspect(index: number): void {
    const point = this.plot().points[index];
    if (point) this.selectedDate.set(point.date);
  }
}
