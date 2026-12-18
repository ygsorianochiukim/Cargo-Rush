import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { catchError, of, startWith, switchMap } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { PublishedPricingService } from '../../services/pricing/published-pricing.service';
import { quotationsOrigin } from '../../services/shared/site-origins';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { PublishedPricing } from './published-pricing';
import { QuotationRequests } from './quotation-requests';
import { QuotationResolutions } from './quotation-resolutions';
import { QuotationsPage } from './quotations.page';

@Component({
  selector: 'app-quotations-workspace',
  imports: [ErrorState, PublishedPricing, QuotationRequests, QuotationResolutions, QuotationsPage, RouterLink, SkeletonRows],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @let result = pricing();
    @if (!ratesOnly()) {
      <nav aria-label="Quotation methods" class="cr-no-print mb-3 flex flex-wrap items-center gap-2">
        @if (result && result.catalog) {
          <a routerLink="/quotations" [queryParams]="{ pricing: 'published' }"
            [attr.aria-current]="published() ? 'page' : null" [class]="tabClass">Published freight</a>
          <a routerLink="/quotations" [queryParams]="{ pricing: 'distance' }"
            [attr.aria-current]="!requestView && !published() && !resolutionView() ? 'page' : null" [class]="tabClass">Distance-based trip</a>
        }
        @if (canViewPricing() || canManage()) {
          <a routerLink="/quotations/requests" [attr.aria-current]="requestView ? 'page' : null"
            [class]="tabClass">Request Quotation</a>
          <a routerLink="/quotations" [queryParams]="{ pricing: 'resolutions' }"
            [attr.aria-current]="resolutionView() ? 'page' : null" [class]="tabClass">Resolutions</a>
        }
        @if (canManage()) {
          <a class="ml-auto px-2 text-sm font-semibold text-cr-blue hover:underline" routerLink="/settings"
            [queryParams]="{ category: 'billing-and-pricing' }">Pricing settings</a>
        }
      </nav>
      @if (published()) {
        <div class="cr-no-print mb-3 flex flex-wrap gap-x-4 gap-y-2 text-sm font-semibold text-cr-blue">
          @if (canViewPricing()) {
            @if (customerPricingEnabled()) {
              <a routerLink="/customer-pricing" class="hover:underline">Customer pricing</a>
            }
            <a routerLink="/customer-pricing" [queryParams]="{ view: 'default' }" class="hover:underline">Default pricing</a>
          }
          @if (portal) {
            <a [href]="portal" class="hover:underline">Open quotations portal</a>
          }
        </div>
      }
    }
    @if (!requestView && !resolutionView() && result === null && method() !== 'distance') {
      <app-skeleton-rows [count]="3" />
    }
    @if (!requestView && !resolutionView() && result === false) {
      <app-error-state message="Could not load published freight pricing." (retry)="reload()" />
    }
    @if (requestView) {
      <app-quotation-requests [canManage]="canManage()" />
    } @else if (resolutionView()) {
      <app-quotation-resolutions />
    } @else if (result && result.catalog && (ratesOnly() || published())) {
      <app-published-pricing [catalog]="result.catalog" [ratesOnly]="ratesOnly()" />
    } @else if (!ratesOnly() && (result !== null || method() === 'distance')) {
      <app-quotations />
    }
  `,
})
export class QuotationsWorkspace {
  readonly ratesOnly = input(false);

  private readonly service = inject(PublishedPricingService);
  private readonly identity = inject(IdentityService);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.queryParamMap);
  protected readonly requestView = this.route.snapshot?.data?.['requestQuotations'] === true;
  private readonly version = signal(0);
  protected readonly canManage = computed(() => this.identity.can('pricing.manage'));
  protected readonly canViewPricing = computed(() => this.identity.can('pricing.view'));
  protected readonly customerPricingEnabled = computed(() => this.identity.customerPricingEnabled?.() === true);
  protected readonly portal = quotationsOrigin();
  protected readonly method = computed(() => this.params()?.get('pricing'));
  protected readonly resolutionView = computed(() =>
    !this.ratesOnly() && this.method() === 'resolutions' && (this.canViewPricing() || this.canManage()));
  protected readonly pricing = toSignal(toObservable(this.version).pipe(
    switchMap(() => this.service.load().pipe(startWith(null), catchError(() => of(false as const)))),
  ), { initialValue: null });
  protected readonly published = computed(() => {
    const result = this.pricing();
    const method = this.method();
    return !this.requestView && !this.resolutionView() && !!result && !!result.catalog
      && (method === 'published' || (method !== 'distance' && result.default_source === 'published'));
  });
  protected readonly tabClass = 'rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm font-semibold text-cr-blue aria-[current=page]:border-cr-blue aria-[current=page]:bg-cr-tint';

  protected reload(): void {
    this.version.update((version) => version + 1);
  }
}
