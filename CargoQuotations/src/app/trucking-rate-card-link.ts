import { DOCUMENT } from '@angular/common';
import { Directive, computed, inject, input } from '@angular/core';
import { portalApiOrigin } from './portal-api-origin';

@Directive({
  selector: 'a[appTruckingRateCard]',
  host: { '[href]': 'href()', '[attr.target]': "downloadPdf() ? null : '_blank'", rel: 'noopener' },
})
export class TruckingRateCardLink {
  readonly downloadPdf = input(false);
  private readonly url = `${portalApiOrigin(inject(DOCUMENT))}/api/v1/quotations/trucking-rate-card.pdf`;
  protected readonly href = computed(() => this.downloadPdf() ? `${this.url}?download=1` : this.url);
}
