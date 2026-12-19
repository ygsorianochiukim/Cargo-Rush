import { ApiService } from '../../services/shared/api.service';
import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal } from '@angular/core';
import estimateTerms from '../../../../../CargoApi/resources/data/estimate-terms.json';
import { ChargeGroup, publishedFreightCharges } from '../../../../../shared/quotations/freight-charge-schedule';
import type { Mode } from '../../../../../shared/quotations/rates';

@Component({
  selector: 'app-freight-charge-schedule',
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: '../../../../../shared/quotations/freight-charge-schedule.html',
  styleUrl: '../../../../../shared/quotations/freight-charge-schedule.css',
})
export class FreightChargeSchedule {
  readonly mode = input<Mode>();
  readonly truckName = input<string>();
  readonly truckSizeId = input<string>();

  private readonly api = inject(ApiService, { optional: true });
  private readonly trucking = signal<ChargeGroup[]>([]);
  readonly readyToPrint = computed(() => this.mode() !== undefined && (this.mode() !== 'truck' || this.trucking().length > 0));
  protected readonly loading = signal(false);
  protected readonly truckingTerms = estimateTerms.additionalCharges;
  protected readonly groups = computed(() => {
    const mode = this.mode();
    return mode === 'truck' ? this.trucking() : mode === undefined ? [] : publishedFreightCharges(mode);
  });

  constructor() {
    effect((cleanup) => {
      if (this.mode() !== 'truck') return;
      const truck = this.truckName();
      this.trucking.set([]);
      const request = this.api?.get<ChargeGroup[]>('pricing/trucking-charges', { truck_name: truck, truck_size_id: this.truckSizeId() });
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
