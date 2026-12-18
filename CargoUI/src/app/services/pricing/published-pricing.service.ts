import { inject, Injectable } from '@angular/core';

import { RateCatalog } from '../../../../../shared/quotations/rates';
import { Estimate } from '../../../../../shared/quotations/estimate';
import { ApiService } from '../shared/api.service';

export type QuoteSource = 'published' | 'distance' | 'per-km';

export interface PublishedPricingSettings {
  available: boolean;
  default_source: QuoteSource;
}

export interface PublishedCatalog {
  id: string;
  label: string;
  rates: RateCatalog;
}

export interface PublishedPricingResponse extends PublishedPricingSettings {
  catalog: PublishedCatalog | null;
}

export interface QuotationResolution {
  id: string;
  number: string;
  date: string;
  estimate: Estimate;
}

@Injectable({ providedIn: 'root' })
export class PublishedPricingService {
  private readonly api = inject(ApiService);

  load() {
    return this.api.get<PublishedPricingResponse>('pricing/published');
  }

  settings() {
    return this.api.get<PublishedPricingSettings>('pricing/published/settings');
  }

  save(defaultSource: QuoteSource) {
    return this.api.put<PublishedPricingSettings>('pricing/published/settings', {
      default_source: defaultSource,
    });
  }

  resolutions(page: number) {
    return this.api.get<{ rows: QuotationResolution[]; page: number; last_page: number }>(
      'pricing/quotation-resolutions', { page },
    );
  }

  recordResolution(estimate: Estimate, requestKey: string) {
    return this.api.post<QuotationResolution>('pricing/quotation-resolutions', {
      estimate, request_key: requestKey,
    });
  }
}
