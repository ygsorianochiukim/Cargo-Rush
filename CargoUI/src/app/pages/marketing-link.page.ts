import { ChangeDetectionStrategy, Component } from '@angular/core';

import { marketingOrigin } from '../services/shared/site-origins';

@Component({
  selector: 'app-marketing-link',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (destination) {
      <a [href]="destination" class="font-medium text-cr-blue hover:underline">Open Cargo Rush Marketing</a>
    } @else {
      <p>Marketing site setup is pending for this environment.</p>
    }
  `,
})
export class MarketingLinkPage {
  protected readonly destination = this.marketingDestination();

  constructor() {
    if (this.destination) window.location.replace(this.destination);
  }

  private marketingDestination(): string | null {
    const origin = marketingOrigin();
    return origin ? `${origin}/marketing${window.location.search}${window.location.hash}` : null;
  }
}
