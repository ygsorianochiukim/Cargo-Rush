import { PercentPipe } from '@angular/common';
import { DashboardSummary } from '../../shared/dashboard-summary';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';

import { GpsService } from '../../services/gps/gps.service';
import { GpsUnit } from '../../models/gps/gps.model';
import { TONE_DOT, toneFor } from '../../shared/status';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';
import { fmt } from '../../shared/format';
import { SkeletonRows } from '../../shared/states';
import { StatusPill } from '../../shared/status-pill';

@Component({
  selector: 'app-gps',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [PercentPipe, DashboardSummary, Card, Icon, StatusPill, SkeletonRows],
  templateUrl: './gps.page.html',
})
export class GpsPage {
  private readonly gpsApi = inject(GpsService);

  protected readonly units = toSignal(this.gpsApi.units(), {
    initialValue: null,
  });

  protected readonly coverage = computed(() => {
    const units = this.units() ?? [];
    const fixed = units.filter(unit => unit.has_fix);
    const moving = fixed.filter(unit => unit.speed_kph > 0);
    return {
      segments: [
        { label: 'Moving', value: moving.length },
        { label: 'Stopped', value: fixed.length - moving.length },
        { label: 'Awaiting GPS', value: units.length - fixed.length },
      ],
      fixed: fixed.length,
      average: moving.length ? Math.round(moving.reduce((sum, unit) => sum + unit.speed_kph, 0) / moving.length) : null,
    };
  });

  protected readonly selectedId = signal<string | null>(null);

  protected readonly selected = computed<GpsUnit | null>(() => {
    const list = this.units() ?? [];
    const id = this.selectedId();
    return list.find((u) => u.id === id) ?? list[0] ?? null;
  });

  protected readonly moving = computed(() => this.coverage().segments[0].value);
  protected readonly stopped = computed(() => this.coverage().segments[1].value);

  protected readonly toneDot = TONE_DOT;
  protected tone(u: GpsUnit) {
    return toneFor(u.status);
  }

  protected readonly fmt = fmt;

  protected pin(u: GpsUnit, axis: 'x' | 'y'): number {
    let h = 0;
    for (const ch of u.id + axis) h = (h * 31 + ch.charCodeAt(0)) % 1000;
    return 14 + (h % 72);
  }
}
