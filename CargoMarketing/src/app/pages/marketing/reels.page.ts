import { DatePipe, DOCUMENT } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { EMPTY, Observable, catchError, exhaustMap, finalize, interval } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

type Status = 'ideas' | 'script' | 'script_approved' | 'queued' | 'rendering' | 'render_failed' | 'preview' | 'approved' | 'published';
type Visual = 'highway' | 'depot' | 'provincial';
interface Scene { caption: string; visual: Visual }
interface Review { views: number | null; shares: number | null; retention: number | null; lesson: string }
interface Reel {
  id: string;
  revision: number;
  status: Status;
  ideas: { topic: string; hook: string }[];
  sources: { topic: string; source: string; url?: string }[];
  idea_index: number | null;
  scenes: Scene[] | null;
  failure_reason: string | null;
  published_at: string | null;
  published_url: string | null;
  review: Review | null;
}
interface ReelIndex {
  ai_configured: boolean;
  renderer_available: boolean;
  reels: { data: Reel[]; current_page: number; last_page: number };
}

@Component({
  selector: 'app-marketing-reels',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, FormsModule, RouterLink],
  templateUrl: './reels.page.html',
  styleUrl: './reels.page.css',
})
export class ReelsPage {
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly endpoint = 'marketing/reels';
  private previewRequest = 0;

  protected readonly index = signal<ReelIndex | null>(null);
  protected readonly reel = signal<Reel | null>(null);
  protected readonly working = signal(false);
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly previewUrl = signal('');
  protected readonly previewLoading = signal(false);
  protected readonly editing = signal(false);
  protected readonly replacingNarration = signal(false);
  protected readonly editingReview = signal(false);
  protected readonly pending = computed(() => ['queued', 'rendering'].includes(this.reel()?.status ?? ''));

  protected readonly labels: Record<Status, string> = {
    ideas: 'Choose an idea', script: 'Script draft', script_approved: 'Ready to render',
    queued: 'Queued for render', rendering: 'Rendering', render_failed: 'Render failed',
    preview: 'Preview ready', approved: 'Approved', published: 'Published',
  };
  protected readonly step: Record<Status, string> = {
    ideas: 'Topic', script: 'Script', script_approved: 'Video', queued: 'Video', rendering: 'Video',
    render_failed: 'Video', preview: 'Video', approved: 'Publish', published: 'Review',
  };
  protected readonly visuals: { id: Visual; label: string }[] = [
    { id: 'highway', label: 'Highway truck' }, { id: 'depot', label: 'Depot' }, { id: 'provincial', label: 'Provincial road' },
  ];

  protected brief = '';
  protected sourceUrl = '';
  protected useTrends = false;
  protected publishedUrl = '';
  protected review: Review = { views: null, shares: null, retention: null, lesson: '' };
  protected scenes: Scene[] = [];
  protected narration: (File | null)[] = [];
  protected withNarration = false;

  constructor() {
    this.loadIndex();
    this.destroyRef.onDestroy(() => this.clearPreview());
    interval(3000).pipe(
      exhaustMap(() => {
        const reel = this.reel();
        if (!reel || !this.pending() || this.working()) return EMPTY;
        return this.api.get<Reel>(this.path(reel.id)).pipe(catchError(() => EMPTY));
      }),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe((updated) => {
      const current = this.reel();
      if (current?.id === updated.id && current.revision === updated.revision && this.pending()) this.apply(updated);
    });
  }

  protected loadIndex(page = 1): void {
    this.loading.set(true);
    this.api.get<ReelIndex>(this.endpoint, { page }).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.loading.set(false)),
    ).subscribe({ next: (index) => this.index.set(index), error: (error) => this.showError(error) });
  }

  protected open(id: string): void {
    this.perform(this.api.get<Reel>(this.path(id)), (reel) => this.openReel(reel));
  }

  protected start(): void {
    this.clearPreview();
    this.reel.set(null);
    this.error.set('');
    this.notice.set('');
  }

  protected generateIdeas(): void {
    this.perform(this.api.post<Reel>(this.endpoint, {
      brief: this.brief.trim() || null, source_url: this.sourceUrl.trim() || null, use_trends: this.useTrends,
    }), (reel) => {
      this.brief = '';
      this.sourceUrl = '';
      this.openReel(reel);
      this.loadIndex();
    });
  }

  protected selectIdea(reel: Reel, index: number): void {
    this.update(reel, 'idea', { idea_index: index }, (updated) => this.openReel(updated));
  }

  protected editScript(reel: Reel): void {
    this.scenes = reel.scenes?.map((scene) => ({ ...scene })) ?? [];
    this.editing.set(true);
    this.error.set('');
  }

  protected addScene(): void {
    this.scenes = [...this.scenes, { caption: '', visual: 'highway' }];
  }

  protected removeScene(index: number): void {
    this.scenes = this.scenes.filter((_, sceneIndex) => sceneIndex !== index);
  }

  protected approveScript(reel: Reel): void {
    const scenes = this.scenes.map((scene) => ({ ...scene, caption: scene.caption.trim() }));
    this.update(reel, 'script', { scenes }, (updated) => this.openReel(updated));
  }

  protected attachNarration(index: number, event: Event): void {
    this.narration[index] = (event.target as HTMLInputElement).files?.[0] ?? null;
  }

  protected resetNarration(): void {
    this.narration = this.scenes.map(() => null);
  }

  protected render(reel: Reel): void {
    const form = new FormData();
    form.append('revision', String(reel.revision));
    if (this.withNarration) {
      for (const file of this.narration) {
        if (file) form.append('narration[]', file);
      }
    }
    this.perform(this.api.postForm<Reel>(this.path(reel.id, 'render'), form), (updated) => this.openReel(updated));
  }

  protected loadPreview(reel: Reel): void {
    this.clearPreview();
    const request = this.previewRequest;
    this.previewLoading.set(true);
    this.api.blob(this.path(reel.id, 'video')).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => {
        if (request === this.previewRequest) this.previewLoading.set(false);
      }),
    ).subscribe({
      next: (video) => {
        if (request === this.previewRequest) this.previewUrl.set(URL.createObjectURL(video));
      },
      error: (error) => {
        if (request === this.previewRequest) this.showError(error);
      },
    });
  }

  protected approveVideo(reel: Reel): void {
    this.update(reel, 'approve');
  }

  protected download(reel: Reel): void {
    this.perform(this.api.blob(this.path(reel.id, 'download')), (video) => {
      const url = URL.createObjectURL(video);
      const link = this.document.createElement('a');
      link.href = url;
      link.download = 'cargo-reel-' + reel.id + '.mp4';
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      this.notice.set('MP4 downloaded.');
    });
  }

  protected markPublished(reel: Reel): void {
    this.update(reel, 'published', { published_url: this.publishedUrl.trim() || null });
  }

  protected reviewDate(reel: Reel): Date {
    return new Date(Date.parse(reel.published_at ?? '') + 7 * 24 * 60 * 60 * 1000);
  }

  protected reviewDue(reel: Reel): boolean {
    return this.reviewDate(reel).getTime() <= Date.now();
  }

  protected saveReview(reel: Reel): void {
    this.update(reel, 'review', this.review, (updated) => {
      this.apply(updated);
      this.editingReview.set(false);
      this.notice.set('Review saved. Your next ideas can use this lesson.');
    });
  }

  private openReel(reel: Reel): void {
    this.clearPreview();
    this.editing.set(reel.status === 'script');
    this.replacingNarration.set(false);
    this.scenes = reel.scenes?.map((scene) => ({ ...scene })) ?? [];
    this.narration = this.scenes.map(() => null);
    this.withNarration = false;
    this.publishedUrl = reel.published_url ?? '';
    this.review = reel.review ? { ...reel.review } : { views: null, shares: null, retention: null, lesson: '' };
    this.editingReview.set(false);
    this.apply(reel);
  }

  private apply(reel: Reel): void {
    this.reel.set(reel);
    this.index.update((index) => index ? {
      ...index, reels: { ...index.reels, data: index.reels.data.map((item) => item.id === reel.id ? reel : item) },
    } : index);
    if (reel.status === 'preview' && !this.previewUrl() && !this.previewLoading()) this.loadPreview(reel);
  }

  private update(reel: Reel, action: string, input: object = {}, complete = (updated: Reel) => this.apply(updated)): void {
    this.perform(this.api.post<Reel>(this.path(reel.id, action), { ...input, revision: reel.revision }), complete);
  }

  private perform<T>(request: Observable<T>, complete: (value: T) => void): void {
    this.working.set(true);
    this.error.set('');
    this.notice.set('');
    request.pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.working.set(false)),
    ).subscribe({ next: complete, error: (error) => this.showError(error) });
  }

  private clearPreview(): void {
    this.previewRequest++;
    if (this.previewUrl()) URL.revokeObjectURL(this.previewUrl());
    this.previewUrl.set('');
    this.previewLoading.set(false);
  }

  private path(id: string, action?: string): string {
    return [this.endpoint, id, action].filter(Boolean).join('/');
  }

  private showError(error: unknown): void {
    const response = error instanceof HttpErrorResponse ? error.error : null;
    const validation = Object.values(response?.errors ?? {}).flat().find((value): value is string => typeof value === 'string');
    this.error.set(validation || response?.message || 'The request failed. Please try again.');
  }
}
