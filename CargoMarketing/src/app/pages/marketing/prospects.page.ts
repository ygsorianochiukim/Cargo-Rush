import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

interface Criteria {
  sector: string;
  region: string;
}

interface Candidate {
  name: string;
  domain: string;
  source_url: string;
  excerpt?: string;
  email: string | null;
}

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
  private searchedCriteria: Criteria | null = null;
  protected readonly result = signal<Candidate[] | null>(null);
  protected readonly list = signal<ProspectList | null>(null);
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

  protected search(): void {
    const criteria = { sector: this.sector.trim(), region: this.region.trim() };
    this.clearFeedback();
    this.searching.set(true);
    this.result.set(null);
    this.api
      .post<Candidate[]>('marketing/prospects/search', criteria)
      .pipe(finalize(() => this.searching.set(false)))
      .subscribe({
        next: (result) => {
          this.searchedCriteria = criteria;
          this.result.set(result);
        },
        error: (error) => this.fail(error, 'Business search failed.'),
      });
  }

  protected saveProspect(candidate: Candidate): void {
    if (!this.searchedCriteria) return;
    this.clearFeedback();
    this.busy.set(true);
    this.api
      .post<Prospect>('marketing/prospects', {
        ...this.searchedCriteria,
        name: candidate.name,
        source_url: candidate.source_url,
        email: candidate.email,
      })
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: (prospect) => {
          this.select(prospect);
          this.load(1);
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

  private fail(error: { error?: { message?: string } }, fallback: string): void {
    this.error.set(error.error?.message ?? fallback);
  }
}
