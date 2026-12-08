import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';

import { Application, Decision, InterviewDetails, InterviewSummary } from '../../models/interview/interview.model';
import { IdentityService } from '../../services/identity/identity.service';
import { InterviewService, interviewError } from '../../services/interview/interview.service';

@Component({
  selector: 'app-interview-review',
  imports: [DatePipe, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './review.page.html',
})
export class ReviewPage {
  private readonly api = inject(InterviewService);
  private readonly identity = inject(IdentityService);
  private readonly router = inject(Router);

  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly loaded = signal(false);
  protected readonly records = signal<InterviewSummary[]>([]);
  protected readonly selected = signal<InterviewDetails | null>(null);
  protected readonly page = signal(1);
  protected readonly lastPage = signal(1);
  protected readonly aiAvailable = signal(false);
  protected readonly canManage = this.identity.can('hr.manage');
  protected readonly decisions: Decision[] = ['Advance', 'Follow up', 'Decline'];
  protected decision: Decision | '' = '';
  protected note = '';

  constructor() { void this.load(1); }

  protected async load(page: number): Promise<void> {
    await this.perform(async () => {
      const { data, meta } = await this.api.queue(page);
      this.records.set(data.interviews);
      this.aiAvailable.set(data.aiAvailable);
      this.page.set(Number(meta?.['page'] ?? page));
      this.lastPage.set(Number(meta?.['last_page'] ?? 1));
      this.loaded.set(true);
    });
  }

  protected async open(id: string): Promise<void> {
    await this.perform(async () => {
      const record = await this.api.review(id);
      this.selected.set(record);
      this.decision = record.decision ?? '';
      this.note = record.reviewerNote;
    });
  }

  protected async assess(id: string): Promise<void> {
    await this.perform(async () => this.selected.set(await this.api.assess(id)));
  }

  protected async save(id: string): Promise<void> {
    const decision = this.decision;
    if (!decision) return;
    await this.perform(async () => {
      const record = await this.api.decide(id, decision, this.note);
      this.selected.set(record);
      this.records.update(rows => rows.map(row => row.id === id ? { ...row, decision: record.decision } : row));
      this.notice.set('Decision saved.');
    });
  }

  protected async signOut(): Promise<void> {
    await this.perform(async () => {
      await firstValueFrom(this.identity.logout());
      await this.router.navigateByUrl('/');
    });
  }

  protected details(application: Application): [string, string][] {
    return [
      ['Email', application.email], ['Phone', application.phone], ['Education', application.education],
      ['School or program', application.school], ['Relevant experience', application.years],
      ['Experience summary', application.experience], ['License status', application.licenseStatus],
      ['License class', application.licenseClass], ['Expiration date', application.licenseExpiry],
    ];
  }

  private async perform(action: () => Promise<void>): Promise<void> {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    try { await action(); }
    catch (error) { this.error.set(interviewError(error, 'Could not complete the request. Try again.')); }
    finally { this.busy.set(false); }
  }
}
