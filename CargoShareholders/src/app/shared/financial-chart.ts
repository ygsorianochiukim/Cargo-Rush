import { Meaning } from './meaning';
import { indexAt } from '../../../../shared/dashboard/inspection';
import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, output, signal } from '@angular/core';

type FinancialSeries = { label: string; values: (number | null)[] };

const exact = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
  minimumFractionDigits: 0,
  maximumFractionDigits: 2,
});
const compact = new Intl.NumberFormat('en-PH', {
  notation: 'compact',
  maximumFractionDigits: 2,
});

function cashAxis(low: number, high: number) {
  const approximateStep = Math.max(1, (high - low) / 4);
  const place = 10 ** Math.floor(Math.log10(approximateStep));
  const step =
    ([1, 2, 2.5, 5, 10].find((factor) => factor * place >= approximateStep) ?? 10) * place;
  const min = Math.floor(low / step) * step;
  const max = Math.max(min + step, Math.ceil(high / step) * step);
  const ticks = Array.from(
    { length: Math.round((max - min) / step) + 1 },
    (_, i) => max - i * step,
  );
  return { min, max, ticks };
}

@Component({
  selector: 'app-financial-chart',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Meaning],
  templateUrl: './financial-chart.html',
  styleUrl: './financial-chart.css',
})
export class FinancialChart {
  readonly heading = input.required<string>();
  readonly description = input('');
  readonly kind = input.required<'columns' | 'lines'>();
  readonly categories = input.required<string[]>();
  readonly series = input.required<FinancialSeries[]>();
  readonly reserve = input<number | null>(null);

  readonly explanations = input<{ summary: string; detail: string }[]>([]);
  readonly selection = input<number | null>(null);
  readonly categorySelected = output<number>();

  protected readonly indexAt = indexAt;
  protected readonly visible = signal(false);
  protected readonly index = linkedSignal(() => this.selection() ?? this.categories().length - 1);
  protected readonly change = computed(() => {
    if (this.selection() === null) return null;
    const [selected, previous] = this.series().map(item => item.values[this.index()]);
    if (selected == null || previous == null) return null;
    const delta = selected - previous;
    if (!delta) return 'Unchanged';
    return this.currency(Math.abs(delta)) + (delta > 0 ? ' higher' : ' lower');
  });

  protected choose(index: number) {
    this.inspect(index);
    this.categorySelected.emit(index);
  }
  protected readonly spoken = computed(() => [
    this.categories()[this.index()],
    ...this.series().map(item => item.label + ' ' + this.currency(item.values[this.index()])),
  ].join(', '));

  protected inspect(index: number) {
    this.index.set(index);
    this.visible.set(true);
  }

  protected readonly grouped = computed(
    () => this.kind() === 'columns' && this.series().length > 1,
  );
  protected readonly axis = computed(() => {
    const values = this.series().flatMap((series) =>
      series.values.filter((value) => value !== null),
    );
    const reserve = this.reserve();
    if (reserve !== null) values.push(reserve);
    const low = values.length === 0 ? 0 : Math.min(...values);
    const high = values.length === 0 ? 0 : Math.max(...values);
    if (this.kind() === 'columns') return cashAxis(Math.min(0, low), Math.max(0, high));
    const padding = Math.max(
      (high - low) * 0.12,
      Math.max(Math.abs(low), Math.abs(high)) * 0.025,
      1,
    );
    return cashAxis(low >= 0 ? Math.max(0, low - padding) : low - padding, high + padding);
  });

  protected readonly marks = computed(() =>
    this.series().map((series, seriesIndex) => {
      const width = 100 / this.categories().length;
      const offset = this.grouped()
        ? (seriesIndex - (this.series().length - 1) / 2) * width * 0.34
        : 0;
      const points = series.values.flatMap((value, index) =>
        value === null
          ? []
          : [
              {
                index,
                value,
                x: (index + 0.5) * width + offset,
                y: this.y(value),
              },
            ],
      );
      return { ...series, points, line: points.map(({ x, y }) => `${x},${y}`).join(' ') };
    }),
  );

  protected y(value: number): number {
    const { min, max } = this.axis();
    return 100 * ((max - value) / (max - min));
  }

  protected currency(cents: number | null): string {
    return cents === null ? 'Unavailable' : exact.format(cents / 100);
  }

  protected tick(cents: number): string {
    const prefix = cents < 0 ? '−₱' : '₱';
    return prefix + compact.format(Math.abs(cents) / 100);
  }
}
