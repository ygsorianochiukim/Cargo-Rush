import { CurrencyPipe, DecimalPipe } from '@angular/common';
import { SmoothChange } from './smooth-change';
import { ChangeDetectionStrategy, Component, computed, inject, input, linkedSignal, signal } from '@angular/core';
import { Breakdown, Layout, ringRows, savedLayout, saveLayout, sparkPath, sparkPoints } from '../../../../shared/dashboard/summary';
import { indexAt } from '../../../../shared/dashboard/inspection';

@Component({
  selector: 'app-dashboard-summary',
  hostDirectives: [SmoothChange],
  imports: [CurrencyPipe, DecimalPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: '../../../../shared/dashboard/summary.html',
})
export class DashboardSummary {
  readonly dashboard = input.required<string>();
  readonly title = input.required<string>();
  readonly heading = input.required<string>();
  readonly total = input.required<string | number>();
  readonly segments = input.required<Breakdown[]>();
  readonly money = input(false);
  protected readonly active = signal<number | null>(null);
  protected readonly rows = computed(() => ringRows(this.segments()));
  protected readonly layout = linkedSignal(() => savedLayout(this.dashboard()));

  private readonly motion = inject(SmoothChange);

  protected choose(layout: Layout) {
    this.motion.start();
    this.layout.set(layout);
    saveLayout(this.dashboard(), layout);
  }
}

@Component({
  selector: 'app-dashboard-spark',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [CurrencyPipe, DecimalPipe],
  templateUrl: '../../../../shared/dashboard/spark.html',
})
export class DashboardSpark {
  readonly values = input.required<number[]>();
  readonly label = input.required<string>();
  readonly periods = input.required<string[]>();
  readonly money = input(false);
  protected readonly indexAt = indexAt;
  protected readonly visible = signal(false);
  protected readonly index = linkedSignal(() => Math.max(0, this.values().length - 1));
  protected readonly points = computed(() => sparkPoints(this.values()));
  protected readonly path = computed(() => sparkPath(this.values()));

  protected inspect(index: number) {
    this.index.set(index);
    this.visible.set(true);
  }
}
