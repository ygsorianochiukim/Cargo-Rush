import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { map, of } from 'rxjs';

import { Vehicle } from '../../models/vehicle/vehicle.model';
import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { truckOwnerSpec } from '../../services/trucker/truck-owner.form';
import { vehicleSpec } from '../../services/vehicle/vehicle.form';
import { VehicleService } from '../../services/vehicle/vehicle.service';
import { Card } from '../../shared/card';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { OwnerLoginNotice } from '../../shared/owner-login-notice';
import { recordList } from '../../shared/record-list';
import { EmptyState, ErrorState, SkeletonRows } from '../../shared/states';
import { StatusPill } from '../../shared/status-pill';
import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-vehicles',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Icon, OwnerLoginNotice, StatusPill, SkeletonRows, EmptyState, ErrorState, TableView],
  templateUrl: './vehicles.page.html',
})
export class VehiclesPage {
  private readonly vehiclesApi = inject(VehicleService);
  private readonly identity = inject(IdentityService);
  protected readonly canEditVehicles = computed(() => this.identity.can('vehicles.manage'));
  protected readonly canViewOwners = computed(() => this.canEditVehicles() || this.identity.can('truckers.view'));
  protected readonly canAddOwner = computed(() => this.identity.can('truckers.manage'));
  protected readonly tab = signal<'vehicles' | 'owners'>('vehicles');
  protected readonly ownerSpec = truckOwnerSpec();
  protected readonly owners = recordList(this.ownerSpec, () =>
    this.canViewOwners() ? allPages((query) => this.vehiclesApi.owners(query)) : of([]),
  );
  private readonly spec = vehicleSpec(this.owners.rows);

  protected readonly list = recordList<Vehicle>(this.spec, () =>
    this.vehiclesApi.list().pipe(map((res) => res.data)),
  );

  private readonly serviceIntervalKm = 20000;

  protected servicePct(v: Vehicle): number {
    const remaining = v.next_service_km - v.odometer_km;

    return Math.max(0, Math.min(100, Math.round((1 - remaining / this.serviceIntervalKm) * 100)));
  }

  protected serviceDue(v: Vehicle): boolean {
    return v.km_to_service <= 2000;
  }

  protected km = fmt.km;
  protected kg = fmt.kg;
  protected money = fmt.money;

  protected rate(bp: number): string {
    return `${(bp / 100).toFixed(bp % 100 === 0 ? 0 : 1)}%`;
  }
}
