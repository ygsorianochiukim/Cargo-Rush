import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, Subscription, finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

type ResolutionStatus = 'pending' | 'approved' | 'rejected' | 'published';

export interface ShareholderResolution {
  id: string;
  number: string;
  change: string;
  title: string;
  status: ResolutionStatus;
  memo: string | null;
  notice_type: 'memo' | 'announcement' | null;
  can_edit: boolean;
  can_publish: boolean;
  superseded: boolean;
  submitted_at: string;
  decided_at: string | null;
}

interface ResolutionList {
  resolutions: ShareholderResolution[];
  can_submit_memo: boolean;
  page: number;
  last_page: number;
}

@Component({
  selector: 'app-shareholder-resolutions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, FormsModule, RouterLink],
  templateUrl: './resolutions.page.html',
  styleUrl: '../../shared/report-controls.css',
})
export class ResolutionsPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);
  private listRequest?: Subscription;

  protected readonly number = signal('');
  protected readonly list = signal<ResolutionList | null>(null);
  protected readonly loading = signal(false);
  protected readonly listFailed = signal(false);
  protected readonly submitting = signal(false);
  protected readonly submitError = signal('');
  protected readonly submittedNumber = signal('');
  protected readonly editing = signal<string | null>(null);
  protected readonly statusLabel: Record<ResolutionStatus, string> = {
    pending: 'Pending review',
    approved: 'Approved',
    rejected: 'Rejected',
    published: 'Published',
  };

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((params) => {
      this.number.set(params.get('number') ?? '');
      this.load();
    });
  }

  protected load(page = 1): void {
    this.listRequest?.unsubscribe();
    this.editing.set(null);
    this.loading.set(true);
    this.listFailed.set(false);
    this.listRequest = this.api.get<ResolutionList>('shareholders/resolutions', { page, number: this.number() }).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.loading.set(false)),
    ).subscribe({
      next: (list) => this.list.set(list),
      error: () => this.listFailed.set(true),
    });
  }

  protected submitNotice(form: HTMLFormElement, notice?: ShareholderResolution): void {
    if (this.loading() || this.submitting() || !this.list()?.can_submit_memo) return;
    const input = new FormData(form);
    const content = {
      title: String(input.get('title') ?? '').trim(),
      body: String(input.get('body') ?? '').trim(),
    };
    const request = notice
      ? this.api.patch<ShareholderResolution>(`shareholders/resolutions/notices/${notice.id}`, content)
      : this.api.post<ShareholderResolution>('shareholders/resolutions/notices', { ...content, type: input.get('type') });
    this.save(request, form);
  }

  protected editNotice(notice: ShareholderResolution): void {
    this.submitError.set('');
    this.editing.update(id => id === notice.id ? null : notice.id);
  }

  protected publishDraft(notice: ShareholderResolution): void {
    if (!notice.can_publish || this.submitting() || this.loading()) return;
    this.save(this.api.post<ShareholderResolution>(`shareholders/resolutions/notices/${notice.id}/publish`, {}));
  }

  private save(request: Observable<ShareholderResolution>, form?: HTMLFormElement): void {
    this.submitting.set(true);
    this.submitError.set('');
    this.submittedNumber.set('');
    request.pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.submitting.set(false)),
    ).subscribe({
      next: (resolution) => {
        form?.reset();
        this.submittedNumber.set(resolution.number);
        this.load();
      },
      error: (response) => {
        const errors = response.error?.errors;
        this.submitError.set(errors?.title?.[0] ?? errors?.body?.[0] ??
          response.error?.message ?? 'Could not publish the notice. Try again.');
      },
    });
  }
}
