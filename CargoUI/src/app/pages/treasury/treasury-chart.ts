import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, signal } from '@angular/core';
import { TreasuryDay } from '../../models/finance/cash-flow-source.model';
import { indexAt } from '../../../../../shared/dashboard/inspection';
import { fmt } from '../../shared/format';

export type TreasuryMetric = 'balance_cents' | 'inflow_cents' | 'outflow_cents';
const axis = new Intl.NumberFormat('en-PH', { notation: 'compact', maximumFractionDigits: 2 });

@Component({
  selector: 'app-treasury-chart',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe],
  host: { class: 'block min-w-0' },
  template: `
    @let graph = plot();
    @if (graph.points.length) {
      <div class="relative" [class]="mini() ? 'h-full' : 'mt-2 ml-14 h-36'">
        @if (!mini()) {
          @for (tick of graph.ticks; track tick.value) {
            <div class="absolute inset-x-0 border-t border-dashed border-cr-line" [style.top.%]="tick.y">
              <span class="cr-num absolute right-full mr-2 -translate-y-1/2 text-[10px] whitespace-nowrap text-cr-ink-muted">{{ tick.label }}</span>
            </div>
          }
        }
        <svg class="absolute inset-0 size-full overflow-visible" aria-hidden="true" viewBox="0 0 100 100" preserveAspectRatio="none">
          <defs>
            <linearGradient [id]="gradient()" x1="0" x2="0" y1="0" y2="1">
              <stop offset="0%" stop-color="currentColor" stop-opacity=".22"/>
              <stop offset="100%" stop-color="currentColor" stop-opacity=".015"/>
            </linearGradient>
          </defs>
          <path [attr.d]="graph.line + ' L100 100 H0 Z'" [attr.fill]="'url(#' + gradient() + ')'" />
          <path [attr.d]="graph.line" stroke="currentColor" fill="none" stroke-linejoin="round"
            vector-effect="non-scaling-stroke" [attr.stroke-width]="mini() ? 1.8 : 2.5" />
        </svg>
        @let point = graph.points[index()];
        @if (mini() && preview()) {
          <span class="dash-guide" [style.left.%]="point.x" [style.top.%]="point.y"></span>
          <span class="dash-tip spark-tip" role="tooltip" aria-live="polite">
            {{ point.date | date:'MMM d, y' }}
            <strong>{{ fmt.pesos(point.value) }}</strong>
          </span>
        }
        @if (!mini()) {
          <div class="absolute bottom-0 border-l border-dashed border-current" [style.left.%]="point.x"
            [style.top.%]="point.y">
            <span class="absolute size-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-[3px] border-current bg-cr-surface"></span>
          </div>
          <div class="pointer-events-none absolute top-0 -translate-x-1/2 rounded-control border border-cr-line bg-cr-surface px-3 py-1.5 text-xs whitespace-nowrap shadow-card"
            [style.left]="'clamp(65px,' + point.x + '%,100% - 65px)'">
            <span class="text-cr-ink-muted">{{ point.date | date:'MMM d, y' }}</span>
            <strong class="cr-num block text-sm font-semibold text-cr-ink">{{ fmt.pesos(point.value) }}</strong>
          </div>
          <input type="range" min="0" [max]="graph.points.length - 1" [value]="index()"
            class="absolute inset-0 size-full cursor-crosshair opacity-0"
            aria-label="Inspect daily amounts" [attr.aria-valuetext]="point.date + ' ' + fmt.pesos(point.value)"
            (input)="index.set($any($event.target).valueAsNumber)"
            (pointermove)="inspect($event)" />
          <div class="absolute inset-x-0 top-full mt-2 flex justify-between text-[11px] text-cr-ink-muted">
            @for (i of graph.labels; track i) {
              <span>{{ graph.points[i].date | date:'MMM d' }}</span>
            }
          </div>
        }
      </div>
    }
  `,
  styles: `
    :host:has(input:focus-visible) { outline: 2px solid currentColor; outline-offset: 4px; }
  `,
})
export class TreasuryChart {
  readonly rows = input.required<TreasuryDay[]>();
  readonly metric = input.required<TreasuryMetric>();
  readonly mini = input(false);
  protected readonly fmt = fmt;
  protected readonly gradient = computed(() => (this.mini() ? 'spark-' : 'trend-') + this.metric());
  protected readonly index = linkedSignal(() => Math.max(0, this.rows().length - 1));
  protected readonly plot = computed(() => {
    const rows = this.rows();
    const values = rows.map(row => row[this.metric()]);
    const max = Math.max(...values);
    const min = Math.min(...values);
    const scale = (value: number) => max === min ? 65 : 92 - (value - min) / (max - min) * 77;
    const points = rows.map(({ date }, i) => ({
      date, value: values[i], x: 100 * i / Math.max(1, rows.length - 1), y: scale(values[i]),
    }));
    return {
      points,
      line: 'M' + points.map(p => p.x + ' ' + p.y).join(' L'),
      ticks: (min === max ? [min] : [min, (max + min) / 2, max]).map(value => ({
        value, y: scale(value), label: '₱' + axis.format(value / 100),
      })),
      labels: [0, 1, 2, 3].map(i => Math.round(i * (rows.length - 1) / 3)),
    };
  });

  readonly preview = signal(false);
  inspect(event: PointerEvent): void {
    this.index.set(indexAt(event, this.rows().length));
    this.preview.set(true);
  }

  navigate(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
      this.preview.set(false);
      return;
    }
    const last = this.rows().length - 1;
    if (last < 0) return;
    const keys: Record<string, number> = {
      ArrowLeft: Math.max(0, this.index() - 1), ArrowRight: Math.min(last, this.index() + 1),
      Home: 0, End: last,
    };
    if (!Object.hasOwn(keys, event.key)) return;
    event.preventDefault();
    this.index.set(keys[event.key]);
    this.preview.set(true);
  }
}
