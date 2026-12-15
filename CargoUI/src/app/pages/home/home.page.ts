import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';

import { IdentityService } from '../../services/identity/identity.service';
import { Icon } from '../../shared/icon';
import { TripDialog } from '../../shared/trip-dialog';
import { BusinessDashboardPage } from '../business-dashboard/business-dashboard.page';
import { DashboardPage } from '../dashboard/dashboard.page';

const setupTasks = [
  { key: 'drivers', permission: 'drivers.manage', label: 'Add drivers' },
  { key: 'vehicles', permission: 'vehicles.manage', label: 'Add vehicles' },
  { key: 'customers', permission: 'customers.manage', label: 'Add a billing customer if needed' },
];

@Component({
  selector: 'app-home',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [BusinessDashboardPage, DashboardPage, Icon, RouterLink],
  templateUrl: './home.page.html',
})
export class HomePage {
  private readonly identity = inject(IdentityService);
  private readonly tripDialog = inject(TripDialog);
  private readonly pagesByKey = computed(
    () => new Map((this.identity.navigation() ?? []).map((page) => [page.key, page])),
  );

  protected readonly business = computed(() => this.identity.can('finance.view'));
  protected readonly setupTasks = computed(() => {
    if (!this.identity.can('trips.manage')) return [];

    return setupTasks.flatMap((task) => {
      const page = this.pagesByKey().get(task.key);
      return page && this.identity.can(task.permission) ? [{ ...task, route: page.route }] : [];
    });
  });

  protected newTrip(): void {
    if (this.identity.can('trips.manage')) this.tripDialog.create();
  }
}
