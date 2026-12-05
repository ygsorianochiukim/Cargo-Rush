import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize, map } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

interface Criteria {
  sector: string;
  region: string;
}

interface BusinessContact {
  name: string;
  source_url: string;
  email: string | null;
}

interface Candidate extends BusinessContact {
  domain: string;
  excerpt?: string;
}

interface GooglePlace {
  id: string;
  name: string;
  address: string | null;
  maps_url: string | null;
  website_url: string | null;
  attributions: { name: string; url: string | null }[];
}

type SearchProvider = 'google' | 'brave';
type SearchResults =
  | { provider: 'google'; companies: GooglePlace[] }
  | { provider: 'brave'; companies: Candidate[]; criteria: Criteria };

type ProspectStatus = 'draft' | 'sending' | 'sent' | 'delivery_unknown' | 'suppressed';

interface Prospect extends Candidate, Criteria {
  id: string;
  subject: string;
  body: string;
  status: ProspectStatus;
}

interface ProspectList {
  enabled: boolean;
  search_ready: boolean;
  search_providers?: Record<SearchProvider, boolean>;
  email_ready: boolean;
  prospects: Prospect[];
}

@Component({
  selector: 'app-marketing-prospects',
  imports: [Card, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './prospects.page.html',
})
export class ProspectsPage {
  private readonly api = inject(ApiService);
  protected sector = 'Wholesale distributors';
  protected region = 'Northern Mindanao';
  protected email = '';
  protected subject = '';
  protected body = '';
  protected approved = false;
  protected verifiedName = '';
  protected verifiedUrl = '';
  protected verifiedEmail = '';
  protected readonly result = signal<SearchResults | null>(null);
  protected readonly list = signal<ProspectList | null>(null);
  private readonly providerPreference = signal<SearchProvider | null>(null);
  protected readonly provider = computed(() => {
    const data = this.list();
    return (
      this.providerPreference() ??
      (data?.search_providers?.google || !data?.search_ready ? 'google' : 'brave')
    );
  });
  protected readonly searchReady = computed(() => {
    const data = this.list();
    const provider = this.provider();
    return data?.search_providers?.[provider] ?? (provider === 'brave' && !!data?.search_ready);
  });
  protected readonly selected = signal<Prospect | null>(null);
  protected readonly busy = signal(false);
  protected readonly searching = signal(false);
  protected readonly loading = signal(false);
  protected readonly page = signal(1);
  protected readonly lastPage = signal(1);
  protected readonly error = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly statusLabel: Record<ProspectStatus, string> = {
    draft: 'Needs review',
    sending: 'Sending',
    sent: 'Sent',
    delivery_unknown: 'Delivery unconfirmed',
    suppressed: 'Do not contact',
  };
  protected readonly fieldClass =
    'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm';
  protected readonly actionClass =
    'rounded-control px-3 py-2 text-sm font-semibold disabled:opacity-50';

  constructor() {
    this.load();
  }

  protected load(page = this.page(), refreshSelection = false): void {
    this.loading.set(true);
    this.api
      .envelope<ProspectList>('marketing/prospects', { page, per_page: 12 })
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: ({ data, meta }) => {
          this.list.set(data);
          this.page.set(Number(meta?.['page'] ?? 1));
          this.lastPage.set(Number(meta?.['last_page'] ?? 1));
          if (refreshSelection) {
            const updated = data.prospects.find((item) => item.id === this.selected()?.id);
            if (updated) this.select(updated);
          }
        },
        error: (error) => this.fail(error, 'Prospects could not be loaded.'),
      });
  }

  protected chooseProvider(provider: SearchProvider): void {
    this.providerPreference.set(provider);
    this.result.set(null);
    this.clearFeedback();
  }

  protected mapsSearchUrl(): string {
    const query = `${this.sector.trim()} in ${this.region.trim()}, Philippines`;
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(query)}`;
  }

  protected search(): void {
    if (this.searching() || !this.searchReady()) return;

    const criteria = this.currentCriteria();
    const provider = this.provider();
    const params = { ...criteria, provider };
    this.clearFeedback();
    this.searching.set(true);
    this.result.set(null);
    const path = 'marketing/prospects/search';
    const request =
      provider === 'google'
        ? this.api
            .post<GooglePlace[]>(path, params)
            .pipe(map((companies): SearchResults => ({ provider, companies })))
        : this.api
            .post<Candidate[]>(path, params)
            .pipe(map((companies): SearchResults => ({ provider, companies, criteria })));

    request.pipe(finalize(() => this.searching.set(false))).subscribe({
      next: (result) => this.result.set(result),
      error: (error) => this.fail(error, 'Business search failed.'),
    });
  }

  protected saveVerifiedProspect(): void {
    this.saveProspect(
      {
        name: this.verifiedName.trim(),
        source_url: this.verifiedUrl.trim(),
        email: this.verifiedEmail.trim() || null,
      },
      this.currentCriteria(),
      () => {
        this.verifiedName = '';
        this.verifiedUrl = '';
        this.verifiedEmail = '';
      },
    );
  }

  protected saveProspect(contact: BusinessContact, criteria: Criteria, onSaved?: () => void): void {
    if (this.busy()) return;
    this.clearFeedback();
    this.busy.set(true);
    this.api
      .post<Prospect>('marketing/prospects', {
        ...criteria,
        name: contact.name,
        source_url: contact.source_url,
        email: contact.email,
      })
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: (prospect) => {
          onSaved?.();
          this.select(prospect);
          this.load(1);
          this.notice.set('Prospect saved for outreach review.');
        },
        error: (error) => this.fail(error, 'The prospect could not be saved.'),
      });
  }

  protected select(prospect: Prospect): void {
    this.selected.set(prospect);
    this.email = prospect.email ?? '';
    this.subject = prospect.subject;
    this.body = prospect.body;
    this.approved = false;
  }

  protected submit(action: 'save' | 'send' | 'suppress'): void {
    const prospect = this.selected();
    if (!prospect) return;
    this.clearFeedback();
    this.busy.set(true);
    const path = `marketing/prospects/${prospect.id}`;
    const draft = {
      email: this.email.trim() || null,
      subject: this.subject.trim(),
      body: this.body.trim(),
    };
    const request =
      action === 'save'
        ? this.api.patch<Prospect>(path, draft)
        : this.api.post<Prospect>(
            `${path}/${action}`,
            action === 'send' ? { ...draft, approved: this.approved } : {},
          );

    request.pipe(finalize(() => this.busy.set(false))).subscribe({
      next: (updated) => {
        this.select(updated);
        this.load();
        this.notice.set(
          {
            save: 'Draft saved.',
            send: 'The mail provider accepted the email.',
            suppress: 'This business is marked do not contact.',
          }[action],
        );
      },
      error: (error) => {
        this.fail(error, 'The prospect could not be updated.');
        if (action === 'send' && [409, 502].includes(error.status)) this.load(this.page(), true);
      },
    });
  }

  private clearFeedback(): void {
    this.error.set(null);
    this.notice.set(null);
  }

  private currentCriteria(): Criteria {
    return { sector: this.sector.trim(), region: this.region.trim() };
  }

  private fail(error: { error?: { message?: string } }, fallback: string): void {
    this.error.set(error.error?.message ?? fallback);
  }
}
