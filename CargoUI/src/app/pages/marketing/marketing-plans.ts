import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, exhaustMap, timer } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';

interface PlanDraft {
  id: string;
  plan_day: number;
  topic: string;
  content: { hook: string; caption: string; cta: string };
  trend: { topic: string; source: string; url?: string } | null;
}

interface Plan {
  id: string;
  brief: string | null;
  status: 'queued' | 'generating' | 'ready' | 'failed';
  discord_status: 'pending' | 'sending' | 'sent' | 'failed';
  approved_ids: string[] | null;
  failure_reason?: string | null;
  drafts?: PlanDraft[];
  created_at: string;
}

interface Settings {
  channel_id: string | null;
  text_configured: boolean;
  renderer_available: boolean;
  discord_configured: boolean;
  plans: Plan[];
}

@Component({
  selector: 'app-marketing-plans',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Field, FormsModule, RouterLink],
  templateUrl: './marketing-plans.html',
})
export class MarketingPlans {
  readonly brandSaved = input.required<boolean>();
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);

  protected readonly settings = signal<Settings | null>(null);
  protected readonly channel = signal('');
  protected readonly brief = signal('');
  protected readonly plans = signal<Plan[]>([]);
  protected readonly plan = signal<Plan | null>(null);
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
  protected readonly canGenerate = computed(() => this.brandSaved() && this.settings()?.text_configured && this.settings()?.renderer_available
    && this.settings()?.discord_configured && !!this.settings()?.channel_id
    && !this.plans().some(({ status }) => status === 'queued' || status === 'generating'));
  private readonly readyId = computed(() => this.plan()?.status === 'ready' ? this.plan()?.id : null);
  private readonly pollingId = computed(() => {
    const plan = this.plan();
    return plan && (plan.status === 'queued' || plan.status === 'generating'
      || (plan.status === 'ready' && ['pending', 'sending'].includes(plan.discord_status))) ? plan.id : null;
  });

  constructor() {
    this.request(this.api.get<Settings>('marketing/plans'), (settings) => {
      this.settings.set(settings);
      this.channel.set(settings.channel_id ?? '');
      this.plans.set(settings.plans);
      const id = this.route.snapshot.queryParamMap.get('plan') ?? settings.plans[0]?.id;
      if (id) this.open(id);
    });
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
      const id = this.readyId();
      this.images.set({});
      this.imageErrors.set([]);
      const urls: string[] = [];
      const requests = (id ? untracked(this.plan)?.drafts ?? [] : []).map((draft) =>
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

  protected generate(): void {
    if (this.busy() || !this.canGenerate()) return;
    this.selected.set([]);
    this.request(this.api.post<Plan>('marketing/plans', { brief: this.brief().trim() || null }), (plan) => this.store(plan));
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

  protected async copy(draft: PlanDraft): Promise<void> {
    try {
      await navigator.clipboard.writeText([draft.content.hook, draft.content.caption, draft.content.cta].join('\n\n'));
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
