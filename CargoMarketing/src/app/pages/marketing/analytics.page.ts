import { DatePipe, DecimalPipe, DOCUMENT, PercentPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subject, switchMap } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { monitorLeads } from './lead-monitor';
import { LeadMonitorStatus } from './lead-monitor-status';
import { PostingActivity, PostingActivityChart } from './posting-activity';

interface Count {
  key: string;
  total: number;
}

interface Analytics {
  days: number;
  posting?: PostingActivity;
  lead_total: number;
  previous_lead_total?: number;
  unattributed: number;
  engagement: {
    published_posts: number;
    campaign_link_clicks: number | null;
    facebook_views: number | null;
    facebook_clicks: number | null;
    linked_posts: number;
    view_posts: number;
    click_posts: number;
  };
  stages: Count[];
  sources: Count[];
  daily: { date: string; leads: number; views: number }[];
  website: {
    received_data: boolean;
    views: number;
    forms: { quote: number; contact: number; unspecified: number };
    clicks: Count[];
    pages: { path: string; views: number }[];
  };
  top_posts: { id: string; topic: string; leads: number }[];
}

@Component({
  selector: 'app-marketing-analytics',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe, LeadMonitorStatus, PercentPipe, PostingActivityChart, RouterLink],
  templateUrl: './analytics.page.html',
})
export class AnalyticsPage {
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  protected readonly refresh = new Subject<void>();
  protected readonly days = signal(30);
  protected readonly series = signal<'leads' | 'views'>('leads');
  protected readonly monitor = toSignal(
    toObservable(this.days).pipe(
      switchMap((days) =>
        monitorLeads(
          this.document,
          () => this.api.get<Analytics>('marketing/analytics', { days }),
          this.refresh,
        ),
      ),
    ),
  );
  protected readonly maxDay = computed(() =>
    Math.max(1, ...(this.monitor()?.data?.daily ?? []).map((day) => day[this.series()])),
  );
  protected readonly summary = computed(() => {
    const data = this.monitor()?.data;
    if (!data) return null;

    const won = data.stages.find((stage) => stage.key === 'won')?.total ?? 0;
    const lost = data.stages.find((stage) => stage.key === 'lost')?.total ?? 0;
    const closed = won + lost;
    const previous = data.previous_lead_total ?? 0;
    return {
      won,
      closed,
      open: data.lead_total - closed,
      winRate: closed > 0 ? won / closed : null,
      leadChange: previous > 0 ? (data.lead_total - previous) / previous : null,
    };
  });
  protected readonly rankedSources = computed(() =>
    [...(this.monitor()?.data?.sources ?? [])].sort((first, second) => second.total - first.total),
  );
  protected readonly labels: Record<string, string> = {
    new: 'New',
    contacted: 'Contacted',
    qualified: 'Qualified',
    won: 'Won',
    lost: 'Lost',
    website: 'Website forms',
    messenger: 'Messenger',
    manual: 'Manual',
    quote_click: 'Quote link',
    contact_click: 'Contact link',
    phone_click: 'Phone link',
    email_click: 'Email link',
    messenger_click: 'Messenger link',
  };
}
