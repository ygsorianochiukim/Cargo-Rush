import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { isFreightMode } from '../../../shared/quotations/freight-rate-editor';
import { freightCategory, MODES, SERVICES } from '../../../shared/quotations/rates';
import { FreightRateSettings } from './freight-rate-settings';
import { QuotationRateSettings } from './quotation-rate-settings';
import { TruckingRateCardLink } from './trucking-rate-card-link';

@Component({
  selector: 'app-quotation-settings-page',
  host: { class: 'quotation-settings-page' },
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FreightRateSettings, QuotationRateSettings, RouterLink, TruckingRateCardLink],
  template: `
    <div class="page-heading">
      <h1>Quotation settings</h1>
      @if (category().id === 'truck') {
        <a class="button secondary" routerLink="/quotations" [queryParams]="{ mode: 'truck' }">Open route quote</a>
      }
    </div>
    <nav class="card freight-category-nav" aria-label="Freight categories">
      @for (option of categories; track option.id) {
        <a routerLink="/settings" [queryParams]="{ freight: option.id }"
          [attr.aria-current]="category().id === option.id ? 'page' : null">{{ option.label }}</a>
      }
    </nav>
    @if (truckingOpened()) {
      <section class="card panel" aria-labelledby="trucking-settings-title" [hidden]="category().id !== 'truck'">
        <div class="settings-heading">
          <h2 id="trucking-settings-title">Trucking quotation rates</h2>
          <a appTruckingRateCard class="button secondary" aria-label="Print pricing (opens PDF in a new tab)">Print pricing</a>
        </div>
        <app-quotation-rate-settings />
      </section>
    }
    @if (companyFreightMode(); as mode) {
      <app-freight-rate-settings [mode]="mode" />
      <section class="card panel" aria-labelledby="published-settings-title">
        <h2 id="published-settings-title">{{ category().label }} rate cards</h2>
        <p class="muted">Road2Go 2026 published rates</p>
        <ul class="freight-service-list">
          @for (service of services(); track service.id) {
            <li>
              <strong>{{ service.label }}</strong>
              <div class="freight-service-actions">
                <a class="button secondary" routerLink="/rate-cards" [queryParams]="{ service: service.id }"
                  [attr.aria-label]="'View rates for ' + service.label">View rates</a>
                <a class="button primary" routerLink="/quotations" [queryParams]="{ service: service.id }"
                  [attr.aria-label]="'Start quote for ' + service.label">Start quote</a>
              </div>
            </li>
          }
        </ul>
      </section>
    }
  `,
})
export class QuotationSettingsPage {
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly categories = MODES;
  protected readonly category = computed(() => freightCategory(this.params().get('freight')));
  protected readonly companyFreightMode = computed(() => {
    const mode = this.category().id;
    return isFreightMode(mode) ? mode : null;
  });
  protected readonly services = computed(() => SERVICES.filter(({ mode }) => mode === this.category().id));
  protected readonly truckingOpened = signal(false);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe(() => {
      if (this.category().id === 'truck') this.truckingOpened.set(true);
    });
  }
}
