import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, exhaustMap, timer } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { MarketingConnections } from './marketing-connections';
import { IdentityService } from '../../services/identity/identity.service';
import { MarketingContact, PostContact, postCaption } from './post-contact';

interface PlanDraft {
  id: string;
  plan_day: number | null;
  posted_now_day?: number | null;
  replaces_draft_id?: string | null;
  has_image: boolean;
  topic: string;
  content: { hook: string; caption: string; cta: string };
  trend: { topic: string; source: string; url?: string } | null;
  review_revision?: number;
  review_status?: 'pending' | 'rejected' | 'retrying' | 'replacement_queued' | 'replacement_failed' | 'scheduled' | 'publishing' | 'published' | 'publish_failed' | 'missed' | null;
  publish_at?: string | null;
  website_leads_count?: number;
  messenger_leads_count?: number;
  campaign_link_clicks?: number | null;
  facebook_views?: number | null;
  facebook_clicks?: number | null;
}

interface Plan {
  id: string;
  brief: string | null;
  daily_topics?: (string | null)[] | null;
  afternoon_topics?: (string | null)[] | null;
  include_afternoon?: boolean;
  status: 'queued' | 'generating' | 'ready' | 'failed';
  discord_status: 'pending' | 'sending' | 'sent' | 'failed';
  approved_ids: string[] | null;
  failure_reason?: string | null;
  drafts?: PlanDraft[];
  created_at: string;
  first_publish_at?: string | null;
  second_publish_at?: string | null;
}

interface Settings {
  contact?: MarketingContact | null;
  brand_saved: boolean;
  channel_id: string | null;
  text_configured: boolean;
  renderer_available: boolean;
  discord_configured: boolean;
  publishing: PublishingSettings;
  plans: Plan[];
}

interface PublishingSettings {
  page_id: string | null;
  reviewer_id: string | null;
  publish_time: string;
  second_publish_time?: string | null;
  has_token: boolean;
  token_needs_replacement: boolean;
  enabled: boolean;
}

@Component({
  selector: 'app-marketing-plans',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, Field, FormsModule, MarketingConnections, PostContact, RouterLink],
  templateUrl: './marketing-plans.html',
})
export class MarketingPlans {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);
  protected readonly identity = inject(IdentityService);
  protected readonly publishingOnly = this.route.snapshot.data['publishingOnly'] === true;

  protected readonly settings = signal<Settings | null>(null);
  protected readonly contact = computed(() => this.settings()?.contact ?? null);
  protected readonly brandSaved = computed(() => this.settings()?.brand_saved === true);
  protected readonly channel = signal('');
  protected readonly brief = signal('');
  protected readonly dailyTopics = signal(['', '', '', '', '']);
  protected readonly afternoonTopics = signal(['', '', '', '', '']);
  protected readonly twoDailyPosts = signal(false);
  protected readonly duplicateTopics = computed(() => this.hasDuplicateTopics(this.dailyTopics())
    || (this.twoDailyPosts() && this.hasDuplicateTopics(this.afternoonTopics())));
  protected readonly pageId = signal('');
  protected readonly reviewerId = signal('');
  protected readonly pageAccessToken = signal('');
  protected readonly publishTime = signal('09:00');
  protected readonly secondPostEnabled = signal(false);
  protected readonly secondPublishTime = signal('15:00');
  protected readonly validSecondPublishTime = computed(() =>
    !this.secondPostEnabled() || /^(?:1[2-9]|2[0-3]):[0-5][0-9]$/.test(this.secondPublishTime()));
  protected readonly plans = signal<Plan[]>([]);
  protected readonly plan = signal<Plan | null>(null);
  protected readonly scheduledDrafts = computed(() => (this.plan()?.drafts ?? []).filter((draft) => draft.plan_day !== null));
  protected readonly earlyPosts = computed(() => (this.plan()?.drafts ?? []).filter((draft) => draft.posted_now_day != null));
  protected readonly selected = signal<string[]>([]);
  protected readonly images = signal<Record<string, string>>({});
  protected readonly imageErrors = signal<string[]>([]);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly inputClass = 'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm text-cr-ink';
  protected readonly primaryClass = 'rounded-control bg-cr-blue px-4 py-2 text-sm font-semibold text-cr-surface disabled:opacity-50';
  protected readonly secondaryClass = 'rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm font-semibold text-cr-blue disabled:opacity-50';
  protected readonly statusLabels = { queued: 'Queued', generating: 'Generating', ready: 'Ready for review', failed: 'Generation failed' };
  protected readonly canGenerate = computed(() => !this.duplicateTopics() && this.brandSaved() && this.settings()?.text_configured && this.settings()?.renderer_available
    && this.settings()?.discord_configured && !!this.settings()?.channel_id
    && !this.plans().some(({ status }) => status === 'queued' || status === 'generating'));
  protected readonly reviewLabels = {
    pending: 'Awaiting review', rejected: 'Rejected', retrying: 'Regenerating', scheduled: 'Scheduled',
    replacement_queued: 'Replacement queued', replacement_failed: 'Could not generate replacement',
    publishing: 'Publishing', published: 'Published', publish_failed: 'Check Facebook delivery', missed: 'Missed posting date',
  };
  private readonly imageKey = computed(() => {
    const plan = this.plan();
    return plan?.status === 'ready' ? this.scheduledDrafts().filter((draft) => draft.has_image)
      .map((draft) => `${draft.id}:${draft.review_revision ?? 1}`).join(',') : null;
  });
  private readonly pollingId = computed(() => {
    const plan = this.plan();
    return plan && (plan.status === 'queued' || plan.status === 'generating'
      || (plan.status === 'ready' && (plan.first_publish_at || ['pending', 'sending'].includes(plan.discord_status)))) ? plan.id : null;
  });

  constructor() {
    this.loadSettings();
    effect((cleanup) => {
      const id = this.pollingId();
      if (!id) return;
      const updates = timer(3000, 10000).pipe(exhaustMap(() => this.api.get<Plan>(`marketing/plans/${id}`)))
        .subscribe({
          next: (plan) => { if (this.plan()?.id === id && !this.busy()) this.store(plan); },
          error: () => this.error.set('Could not refresh the plan. Reopen it to retry.'),
        });
      cleanup(() => updates.unsubscribe());
    });
    effect((cleanup) => {
      const key = this.imageKey();
      this.images.set({});
      this.imageErrors.set([]);
      const urls: string[] = [];
      const requests = (key ? untracked(this.scheduledDrafts).filter((draft) => draft.has_image) : []).map((draft) =>
        this.api.blob(`marketing/drafts/${draft.id}/image`).subscribe({
          next: (image) => {
            const url = URL.createObjectURL(image);
            urls.push(url);
            this.images.update((current) => ({ ...current, [draft.id]: url }));
          },
          error: () => this.imageErrors.update((ids) => [...ids, draft.id]),
        }));
      cleanup(() => {
        requests.forEach((request) => request.unsubscribe());
        urls.forEach((url) => URL.revokeObjectURL(url));
      });
    });
  }

  protected loadSettings(): void {
    this.request(this.api.get<Settings>('marketing/plans'), (settings) => {
      this.settings.set(settings);
      this.channel.set(settings.channel_id ?? '');
      this.pageId.set(settings.publishing.page_id ?? '');
      this.reviewerId.set(settings.publishing.reviewer_id ?? '');
      this.publishTime.set(settings.publishing.publish_time);
      this.secondPostEnabled.set(!!settings.publishing.second_publish_time);
      this.secondPublishTime.set(settings.publishing.second_publish_time ?? '15:00');
      this.twoDailyPosts.set(!!settings.publishing.second_publish_time);
      this.plans.set(settings.plans);
      if (!this.publishingOnly) {
        const id = this.route.snapshot.queryParamMap.get('plan') ?? settings.plans[0]?.id;
        if (id) this.open(id);
      }
    });
  }

  protected open(id: string): void {
    this.plan.set(null);
    this.selected.set([]);
    this.request(this.api.get<Plan>(`marketing/plans/${encodeURIComponent(id)}`), (plan) => this.store(plan));
  }

  protected saveChannel(): void {
    if (!/^\d{17,20}$/.test(this.channel().trim())) return;
    this.request(this.api.put<{ channel_id: string }>('marketing/plans/channel', { channel_id: this.channel().trim() }), (result) => {
      this.settings.update((settings) => settings && { ...settings, channel_id: result.channel_id });
      this.channel.set(result.channel_id);
      this.notice.set('Discord review channel saved.');
    });
  }

  protected savePublishing(): void {
    if (!this.validSecondPublishTime()) return;

    const token = this.pageAccessToken().trim();
    this.request(this.api.put<PublishingSettings>('marketing/plans/publishing', {
      page_id: this.pageId().trim(),
      reviewer_id: this.reviewerId().trim(),
      publish_time: this.publishTime(),
      second_publish_time: this.secondPostEnabled() ? this.secondPublishTime() : null,
      ...(token ? { page_access_token: token } : {}),
    }), (publishing) => {
      this.settings.update((settings) => settings && { ...settings, publishing });
      this.pageAccessToken.set('');
      this.notice.set('Facebook publishing settings saved.');
    });
  }

  protected slotLabel(plan: Plan, slot: number | null | undefined): string {
    if (slot == null) return '';
    if (!plan.include_afternoon && !plan.second_publish_at) return `Day ${slot}`;

    return `Day ${Math.ceil(slot / 2)} ${slot % 2 === 0 ? 'afternoon' : 'morning'}`;
  }

  private hasDuplicateTopics(topics: string[]): boolean {
    const filled = topics.map((topic) => topic.trim().toLowerCase()).filter(Boolean);
    return new Set(filled).size !== filled.length;
  }

  protected setDailyTopic(index: number, value: string, afternoon = false): void {
    const field = afternoon ? this.afternoonTopics : this.dailyTopics;
    field.update((topics) => topics.map((topic, i) => i === index ? value : topic));
  }

  protected generate(): void {
    if (this.busy() || !this.canGenerate()) return;
    this.selected.set([]);
    const topics = this.dailyTopics().map((topic) => topic.trim() || null);
    const afternoonTopics = this.afternoonTopics().map((topic) => topic.trim() || null);
    this.request(this.api.post<Plan>('marketing/plans', {
      brief: this.brief().trim() || null,
      include_afternoon: this.twoDailyPosts(),
      ...(topics.some(Boolean) ? { daily_topics: topics } : {}),
      ...(this.twoDailyPosts() && afternoonTopics.some(Boolean) ? { afternoon_topics: afternoonTopics } : {}),
    }), (plan) => this.store(plan));
  }

  protected toggle(id: string): void {
    this.selected.update((ids) => ids.includes(id) ? ids.filter((item) => item !== id) : [...ids, id].slice(0, 3));
  }

  protected approve(plan: Plan): void {
    const ids = this.selected();
    if (this.busy() || plan.approved_ids?.length || ids.length < 2 || ids.length > 3) return;
    this.request(this.api.put<Plan>(`marketing/plans/${plan.id}/approval`, { draft_ids: ids }), (approved) => {
      this.store(approved);
      this.notice.set('Posts approved. Download the images and copy the captions for Facebook.');
    });
  }

  protected resend(plan: Plan): void {
    this.request(this.api.post<Plan>(`marketing/plans/${plan.id}/discord`, {}), (updated) => this.store(updated));
  }

  protected checkDiscord(): void {
    this.request(this.api.get<{ accessible: boolean }>('marketing/plans/discord-check'), () => {
      this.notice.set('Discord accepted the token and the bot can view this channel. Make sure the bot can also send messages, embed links, and attach files.');
    });
  }

  protected retryPlan(plan: Plan): void {
    this.request(this.api.post<Plan>(`marketing/plans/${plan.id}/retry`, {}), (updated) => this.store(updated));
  }

  protected retryReplacement(draft: PlanDraft): void {
    this.request(this.api.post<Plan>(`marketing/drafts/${draft.id}/replacement-retry`, {}), (plan) => this.store(plan));
  }

  protected async copy(draft: PlanDraft): Promise<void> {
    try {
      await navigator.clipboard.writeText(postCaption(draft.content, this.contact()));
      this.notice.set(`Day ${draft.plan_day} caption copied.`);
    } catch {
      this.error.set('Clipboard unavailable. Select and copy the text from the post.');
    }
  }

  private store(plan: Plan): void {
    this.plan.set(plan);
    this.plans.update((plans) => plans.some(({ id }) => id === plan.id)
      ? plans.map((current) => current.id === plan.id ? plan : current)
      : [plan, ...plans].slice(0, 10));
  }

  private request<T>(request: Observable<T>, success: (value: T) => void): void {
    this.busy.set(true);
    this.notice.set('');
    this.error.set('');
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (value) => {
        this.busy.set(false);
        success(value);
      },
      error: (response: HttpErrorResponse) => {
        this.busy.set(false);
        const errors = response.error?.errors as Record<string, string[]> | undefined;
        this.error.set(Object.values(errors ?? {})[0]?.[0] ?? response.error?.message ?? 'The request could not be completed.');
      },
    });
  }
}
