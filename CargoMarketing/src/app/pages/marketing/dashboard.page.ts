import { DatePipe, DecimalPipe, DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subject } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { monitorLeads } from './lead-monitor';
import { LeadMonitorStatus } from './lead-monitor-status';

interface LeadChannelIntake {
  configured: boolean;
  last_received_at: string | null;
}

interface MarketingOverview {
  leads: { total: number; website: number; messenger: number; unattributed: number };
  engagement?: {
    campaign_link_clicks: number | null;
    facebook_views: number | null;
    facebook_clicks: number | null;
    linked_posts: number;
    view_posts: number;
    click_posts: number;
  };
  lead_intake?: { website: LeadChannelIntake; messenger: LeadChannelIntake };
  plans: number;
  single_drafts: number;
  scheduled_posts: number;
  published_posts: number;
  recent_plans: {
    id: string;
    brief: string | null;
    status: 'queued' | 'generating' | 'ready' | 'failed';
    created_at: string;
  }[];
}

@Component({
  selector: 'app-marketing-dashboard',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe, LeadMonitorStatus, RouterLink],
  templateUrl: './dashboard.page.html',
})
export class DashboardPage {
  private readonly api = inject(ApiService);
  private readonly refresh = new Subject<void>();
  protected readonly monitor = toSignal(
    monitorLeads(
      inject(DOCUMENT),
      () => this.api.get<MarketingOverview>('marketing/overview'),
      this.refresh,
    ),
    { requireSync: true },
  );
  protected readonly overview = computed(() => this.monitor().data);
  protected readonly engagementMetrics = computed(() => {
    const data = this.overview()?.engagement;
    return data
      ? [
          { label: 'Facebook views', value: data.facebook_views, posts: data.view_posts },
          { label: 'Facebook post clicks', value: data.facebook_clicks, posts: data.click_posts },
          { label: 'Campaign link clicks', value: data.campaign_link_clicks, posts: data.linked_posts },
        ]
      : [];
  });
  protected readonly intakeChannels = [
    { key: 'website', label: 'Website forms' },
    { key: 'messenger', label: 'Facebook Messenger' },
  ] as const;
  protected readonly metrics = computed(() => {
    const leads = this.overview()?.leads;
    return leads
      ? [
          { label: 'Total leads', value: leads.total, query: {} },
          { label: 'Website leads', value: leads.website, query: { channel: 'website' } },
          { label: 'Messenger inquiries', value: leads.messenger, query: { channel: 'messenger' } },
          {
            label: 'Without a source post',
            value: leads.unattributed,
            query: { attribution: 'unattributed' },
          },
        ]
      : [];
  });
  protected readonly statusLabels = {
    queued: 'Queued',
    generating: 'Generating',
    ready: 'Ready for review',
    failed: 'Failed',
  };

  protected load(): void {
    this.refresh.next();
  }
}
