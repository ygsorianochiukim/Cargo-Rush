import { ChangeDetectionStrategy, Component } from '@angular/core';
import { RouterLink } from '@angular/router';
import { QuotationRateSettings } from './quotation-rate-settings';

@Component({
  selector: 'app-quotation-settings-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [QuotationRateSettings, RouterLink],
  template: `
    <div class="page-heading">
      <h1>Quotation settings</h1>
      <a class="button secondary" routerLink="/quotations" [queryParams]="{ mode: 'truck' }">Open route quote</a>
    </div>
    <section class="card panel quotation-settings-page" aria-labelledby="rate-settings-title">
      <h2 id="rate-settings-title">Route quotation rates</h2>
      <app-quotation-rate-settings />
    </section>
  `,
})
export class QuotationSettingsPage {}
