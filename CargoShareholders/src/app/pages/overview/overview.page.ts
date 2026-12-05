import { ChangeDetectionStrategy, Component, inject } from '@angular/core';

import { IdentityService } from '../../services/identity/identity.service';
import { Card } from '../../shared/card';

@Component({
  selector: 'app-shareholder-overview',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card],
  template: `
    <div class="grid items-start gap-4 lg:grid-cols-2">
      <app-card heading="Company" icon="shipments">
        <p class="text-lg font-semibold">{{ me()?.company_name || 'Cargo Rush' }}</p>
      </app-card>
      <app-card heading="Shareholder reports" icon="clipboard">
        <p class="text-sm text-cr-ink-muted">There are no reports available in this portal yet.</p>
      </app-card>
    </div>
  `,
})
export class OverviewPage {
  protected readonly me = inject(IdentityService).me;
}
