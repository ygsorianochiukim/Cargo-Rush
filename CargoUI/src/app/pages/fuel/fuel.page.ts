import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';

import { Router } from '@angular/router';

import { FuelRecord, TripFuel } from '../../models/fuel/fuel.model';
import { fuelSpec } from '../../services/fuel/fuel.form';
import { FuelService } from '../../services/fuel/fuel.service';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { fmt } from '../../shared/format';
import { ListToolbar } from '../../shared/list-toolbar';
import { recordList } from '../../shared/record-list';
import { ErrorState } from '../../shared/states';

import { allPages } from '../../services/shared/all-pages';

@Component({
  selector: 'app-fuel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DataTable, ListToolbar, ErrorState],
  templateUrl: './fuel.page.html',
})
export class FuelPage {
  private readonly fuelApi = inject(FuelService);
  private readonly router = inject(Router);

  protected readonly budget = toSignal(this.fuelApi.budget(), {
    initialValue: null,
  });

  private readonly spec = fuelSpec();

  protected readonly list = recordList<FuelRecord>(this.spec, () =>
    allPages((page) => this.fuelApi.list(page)),
  );

  protected readonly rows = this.list.rows;

  protected readonly label = (f: FuelRecord) => f.receipt_no;

  protected readonly spentPct = computed(() => {
    const b = this.budget();
    if (!b || b.daily_budget_cents === 0) return 0;
    return Math.min(100, Math.round((b.spent_today_cents / b.daily_budget_cents) * 100));
  });

  protected readonly overBudget = computed(() => this.spentPct() >= 90);

  protected readonly remaining = computed(() => {
    const b = this.budget();
    if (!b) return 0;
    return Math.max(0, b.daily_budget_cents - b.spent_today_cents);
  });

  protected readonly totalLitres = computed(() =>
    (this.rows() ?? []).reduce((sum, r) => sum + r.litres, 0),
  );

  protected readonly tripFuel = toSignal(this.fuelApi.trips(), { initialValue: null });
  protected readonly cutoffFor = (trip: TripFuel) => trip.billing_cutoff;

  protected readonly tripLitres = computed(() =>
    (this.tripFuel() ?? []).reduce((sum, r) => sum + (r.litres ?? 0), 0),
  );

  protected readonly tripColumns: Column<TripFuel>[] = [
    { label: 'Trip', kind: 'strong', value: (t) => t.reference, sub: (t) => t.route },
    { label: 'Vehicle', value: (t) => t.vehicle_plate, sub: (t) => t.driver_name },
    { label: 'Litres', kind: 'num', value: (t) => (t.litres === null ? '—' : fmt.litres(t.litres)) },
    {
      label: 'Recorded fuel amount',
      kind: 'num',
      value: (t) => t.recorded_amount_cents == null ? null : fmt.pesos(t.recorded_amount_cents, t.currency),
      sub: (t) => t.fuel_billed_to_owner
        ? 'Owner billing ' + fmt.pesos(t.amount_cents, t.currency) + (t.fuel_paid_by_owner ? ' · Part paid by owner' : '')
        : t.fuel_paid_by_owner ? 'Fuel paid by owner recorded' : null,
    },
    {
      label: 'Delivered',
      kind: 'num',
      value: (t) => fmt.dateTime(t.delivered_at),
      date: (t) => t.delivered_at,
    },
  ];

  protected openTrip(): void {
    void this.router.navigate(['/delivery-logs']);
  }

  protected readonly fmt = fmt;

  protected readonly columns: Column<FuelRecord>[] = [
    { label: 'Vehicle', kind: 'strong', value: (f) => f.vehicle_plate, sub: (f) => f.driver_name },
    { label: 'Litres', kind: 'num', value: (f) => fmt.litres(f.litres) },
    { label: 'Amount', kind: 'num', value: (f) => fmt.pesos(f.amount_cents, f.currency),
      sub: (f) => f.fuel_billed_to_owner ? 'Owner billing' : null },
    { label: 'Paid with', value: (f) => f.paid_by_owner ? 'Paid by owner' : f.payment_source_label },
    { label: 'Odometer', kind: 'num', value: (f) => fmt.km(f.odometer_km) },
    { label: 'Receipt', kind: 'muted', value: (f) => f.receipt_no },
    { label: 'Logged', kind: 'num', value: (f) => fmt.dateTime(f.logged_at), date: (f) => f.logged_at },
    { label: 'Status', kind: 'status', status: (f) => f.status },
  ];
}
