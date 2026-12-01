import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { map, of } from 'rxjs';
import { Trip } from '../../models/trip/trip.model';

import { DashboardService } from '../../services/dashboard/dashboard.service';
import { IdentityService } from '../../services/identity/identity.service';
import { TripService } from '../../services/trip/trip.service';
import { TONE_CLASS, TONE_DOT, toneFor } from '../../shared/status';
import { Bar, BarChart } from '../../shared/bar-chart';
import { Card } from '../../shared/card';
import { ChartTooltip, TooltipRow } from '../../shared/chart-tooltip';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { KpiTile } from '../../shared/kpi-tile';
import { SkeletonRows } from '../../shared/states';
import { StatusPill } from '../../shared/status-pill';
import { TruckCards } from './truck-cards';

import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-dashboard',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TableView, BarChart, Card, ChartTooltip, Icon, KpiTile, SkeletonRows, StatusPill, TruckCards],
  templateUrl: './dashboard.page.html',
})
export class DashboardPage {
  private readonly dashboard = inject(DashboardService);
  private readonly trips = inject(TripService);
  private readonly identity = inject(IdentityService);

  protected readonly canSeeMoney = this.identity.can('finance.view');
  protected readonly canSeeAssets = this.identity.can('assets.view');

  protected readonly kpis = toSignal(this.dashboard.kpis(), {
    initialValue: null,
  });

  protected readonly shipments = toSignal(
    this.trips.list({ per_page: 6 }).pipe(map((r) => r.data)),
    {
      initialValue: null,
    },
  );
  protected readonly cutoffFor = (trip: Trip) => trip.billing_cutoff;

  protected readonly fleet = toSignal(this.dashboard.fleet(), {
    initialValue: null,
  });

  protected readonly activity = toSignal(this.dashboard.activity(), {
    initialValue: null,
  });

  protected readonly deliveries = toSignal(this.dashboard.deliveries(), {
    initialValue: null,
  });

  protected readonly receivables = toSignal(this.dashboard.receivables(), {
    initialValue: null,
  });

  protected readonly assets = toSignal(this.canSeeAssets ? this.dashboard.assets() : of(null), {
    initialValue: null,
  });

  protected readonly assetRows = computed(() => {
    const a = this.assets();

    return a === null
      ? []
      : [
          { label: 'Issued', hint: 'Held by an employee', count: a.assigned },
          { label: 'In stock', hint: 'On the shelf', count: a.available },
          { label: 'Under repair', hint: 'Out for service', count: a.maintenance },
          { label: 'Retired / lost', hint: 'No longer in use', count: a.inactive },
        ];
  });

  protected readonly collectedPct = computed<number | null>(() => {
    return this.receivables()?.collection?.rate_pct ?? null;
  });

  protected readonly fleetTotal = computed(() =>
    (this.fleet() ?? []).reduce((sum, s) => sum + s.count, 0),
  );

  protected readonly deliveryBars = computed<Bar[]>(() => {
    const busiest = this.busiestDay();

    return (this.deliveries() ?? []).map((point) => ({
      key: point.date,
      label: point.day,
      value: point.delivered,
      highlight: point.date === busiest?.date,
      rows: [
        { label: 'Delivered', value: String(point.delivered) },
        { label: 'Date', value: fmt.date(point.date) },
      ],
    }));
  });

  protected readonly busiestDay = computed(() => {
    const list = this.deliveries() ?? [];
    return list.reduce<(typeof list)[number] | null>(
      (best, d) => (!best || d.delivered > best.delivered ? d : best),
      null,
    );
  });

  protected readonly segment = signal<string | null>(null);

  protected fleetRows(seg: { count: number }): TooltipRow[] {
    return [
      { label: 'Vehicles', value: String(seg.count) },
      { label: 'Share of fleet', value: `${this.sharePct(seg.count)}%` },
      { label: 'Fleet size', value: String(this.fleetTotal()) },
    ];
  }

  protected sharePct(count: number): number {
    const total = this.fleetTotal();
    return total === 0 ? 0 : Math.round((count / total) * 100);
  }

  protected tone(status: Parameters<typeof toneFor>[0]) {
    return toneFor(status);
  }

  protected readonly toneClass = TONE_CLASS;
  protected readonly toneDot = TONE_DOT;

  protected eta(value: string | null): string {
    if (!value) return '—';
    return new Date(value).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }

  protected readonly receivablesHint = computed(() => {
    const money = this.receivables();

    return money === null ? undefined : `Last ${money.window_days} days`;
  });

  protected readonly fmt = fmt;

  protected readonly kpiSkeletons = [0, 1, 2, 3];
}
