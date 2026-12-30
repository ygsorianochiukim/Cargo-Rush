import { DashboardSummary, DashboardSpark } from '../../shared/dashboard-summary';
import { DatePipe, DecimalPipe, DOCUMENT, PercentPipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subject, switchMap } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';
import { monitorLeads } from './lead-monitor';
import { DailyMarketingCount, MarketingDailyTrend } from './marketing-daily-trend';
import { MarketingReportHeader } from './marketing-report-header';
import { PostingActivity, PostingActivityChart } from './posting-activity';

interface LeadChannelIntake {
  configured: boolean;
  last_received_at: string | null;
}

interface Performance {
  days: number;
  posting?: PostingActivity;
  lead_total: number;
  previous_lead_total: number;
  stages: { key: string; total: number }[];
  sources: { key: string; total: number }[];
  daily: DailyMarketingCount[];
  website: { received_data: boolean; views: number };
}

interface MarketingOverview {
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
  imports: [
    DashboardSummary, DashboardSpark,
    Card,
    DatePipe,
    DecimalPipe,
    Icon,
    MarketingDailyTrend,
    MarketingReportHeader,
    PercentPipe,
    PostingActivityChart,
    RouterLink,
  ],
  templateUrl: './dashboard.page.html',
  styleUrl: './marketing-report.css',
})
export class DashboardPage {
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  private readonly refresh = new Subject<void>();
  protected readonly days = signal(30);
  protected readonly performance = toSignal(
    toObservable(this.days).pipe(
      switchMap((days) =>
        monitorLeads(
          this.document,
          () => this.api.get<Performance>('marketing/analytics', { days }),
          this.refresh,
        ),
      ),
    ),
  );
  protected readonly monitor = toSignal(
    monitorLeads(
      this.document,
      () => this.api.get<MarketingOverview>('marketing/overview'),
      this.refresh,
    ),
    { requireSync: true },
  );
  protected readonly overview = computed(() => this.monitor().data);
  protected readonly sourceLabels: Record<string, string> = {
    website: 'Website forms',
    messenger: 'Messenger',
    manual: 'Manual',
  };
  protected readonly chartSources = computed(() =>
    [...(this.performance()?.data?.sources ?? [])].sort((a, b) => b.total - a.total),
  );
  protected readonly leadSources = computed(() =>
    this.chartSources().map(source => ({ label: this.sourceLabels[source.key] || source.key, value: source.total })),
  );
  private readonly dateFormat = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
  protected readonly dailyDates = computed(() =>
    this.performance()?.data?.daily.map(day => this.dateFormat.format(new Date(day.date))) ?? [],
  );
  protected readonly dailyLeads = computed(() => this.performance()?.data?.daily.map(day => day.leads) ?? []);
  protected readonly dailyViews = computed(() => this.performance()?.data?.daily.map(day => day.views) ?? []);
  protected readonly leadChange = computed(() => {
    const data = this.performance()?.data;
    return data && data.previous_lead_total > 0
      ? (data.lead_total - data.previous_lead_total) / data.previous_lead_total
      : null;
  });
  protected readonly won = computed(
    () => this.performance()?.data?.stages.find((stage) => stage.key === 'won')?.total ?? 0,
  );
  protected readonly engagementMetrics = computed(() => {
    const data = this.overview()?.engagement;
    return data
      ? [
          { label: 'Facebook views', value: data.facebook_views, posts: data.view_posts },
          { label: 'Facebook post clicks', value: data.facebook_clicks, posts: data.click_posts },
          {
            label: 'Campaign link clicks',
            value: data.campaign_link_clicks,
            posts: data.linked_posts,
          },
        ]
      : [];
  });
  protected readonly intakeChannels = [
    { key: 'website', label: 'Website forms' },
    { key: 'messenger', label: 'Facebook Messenger' },
  ] as const;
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
