import { DOCUMENT } from '@angular/common';
import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal } from '@angular/core';
import { map } from 'rxjs';
import estimateTerms from '../../../CargoApi/resources/data/estimate-terms.json';
import { ChargeGroup, publishedFreightCharges } from '../../../shared/quotations/freight-charge-schedule';
import { money } from '../../../shared/quotations/estimate';
import type { Mode } from '../../../shared/quotations/rates';
import { portalApiOrigin } from './portal-api-origin';
import { TRUCKING_CHARGE_REVISION } from './quotation-settings-api';
@Component({
  selector: 'app-freight-charge-schedule',
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: '../../../shared/quotations/freight-charge-schedule.html',
  styleUrl: '../../../shared/quotations/freight-charge-schedule.css',
})
export class FreightChargeSchedule {
  readonly mode = input<Mode>();
  readonly truckName = input<string>();
  readonly truckSizeId = input<string>();
  readonly provisionalRates = input(false);
  readonly routeFreight = input<number>();
  private readonly revision = inject(TRUCKING_CHARGE_REVISION);

  private readonly http = inject(HttpClient, { optional: true });
  private readonly origin = portalApiOrigin(inject(DOCUMENT));
  private readonly trucking = signal<ChargeGroup[]>([]);
  readonly hasUnsetRates = computed(() => this.trucking().some(group => group.has_unset_rates));
  readonly readyToPrint = computed(() => this.mode() !== undefined && (this.mode() !== 'truck' || this.trucking().length > 0));
  protected readonly loading = signal(false);
  protected readonly truckingTerms = estimateTerms.additionalCharges;
  protected readonly groups = computed(() => {
    const mode = this.mode();
    if (mode !== 'truck') return mode === undefined ? [] : publishedFreightCharges(mode);
    const amount = this.routeFreight();
    if (amount == null) return this.trucking();
    const cents = Math.round(amount * 100);
    return this.trucking().map(group => ({
      ...group,
      terms: group.terms.map(term => ({
        ...term,
        charges: term.charges.map(charge => {
          if (charge.freight_bp == null) return charge;
          const fee = Math.round(cents * charge.freight_bp / 10000) / 100;
          return { ...charge, rate: `${charge.rate} · ${money.format(fee)} at this estimate` };
        }),
      })),
    }));
  });

  constructor() {
    effect((cleanup) => {
      if (this.mode() !== 'truck') return;
      this.revision();
      const truck = this.truckName();
      const id = this.truckSizeId();
      this.trucking.set([]);
      const request = this.http?.get<{ data: ChargeGroup[] }>(`${this.origin}/api/v1/quotations/trucking-charges`, {
        params: {
          ...(truck ? { truck_name: truck } : {}), ...(id ? { truck_size_id: id } : {}),
          ...(this.provisionalRates() ? { provisional_rates: '1' } : {}),
        },
      }).pipe(map(({ data }) => data));
      if (!request) return;

      this.loading.set(true);
      const subscription = request.subscribe({
        next: (groups) => { this.trucking.set(groups); this.loading.set(false); },
        error: () => this.loading.set(false),
      });
      cleanup(() => subscription.unsubscribe());
    });
  }
}
