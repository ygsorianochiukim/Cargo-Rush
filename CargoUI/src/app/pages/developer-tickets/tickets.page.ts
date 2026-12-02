import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';

import { Icon } from '../../shared/icon';
import { TicketConversation } from './ticket-conversation';
import { DeveloperTicket, TicketAction, TicketService } from './ticket.service';

@Component({
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe, Icon, TicketConversation],
  templateUrl: './tickets.page.html',
})
export class TicketsPage {
  private readonly api = inject(TicketService);
  protected readonly reviewing = inject(ActivatedRoute).snapshot.data['review'] === true;
  protected readonly tickets = signal<DeveloperTicket[]>([]);
  protected readonly expanded = signal<string | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly busy = signal(false);
  protected readonly page = signal(1);
  protected readonly lastPage = signal(1);
  protected readonly statusLabels: Record<DeveloperTicket['status'], string> = {
    queued: 'Queued for agent',
    working: 'Agent working',
    needs_attention: 'Needs attention',
    awaiting_reply: 'Awaiting reply',
    review: 'PR awaiting review',
    merged: 'PR merged',
    closed: 'PR closed',
    resolved: 'Resolved',
  };
  protected readonly prLabels: Record<string, string> = {
    draft: 'Draft',
    review_required: 'Review required',
    changes_requested: 'Changes requested',
    approved: 'Approved',
    merged: 'Merged',
    closed: 'Closed',
  };

  constructor() {
    this.load();
  }

  protected load(page = this.page()): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.error.set('');
    this.api.list(this.reviewing, page).subscribe({
      next: (response) => {
        this.tickets.set(response.data);
        this.page.set(page);
        this.lastPage.set(Math.max(1, Math.ceil(Number(response.meta?.['total'] ?? 0) / Number(response.meta?.['per_page'] ?? 25))));
        this.loading.set(false);
      },
      error: () => {
        this.loading.set(false);
        this.error.set('Could not load tickets. Try refreshing.');
      },
    });
  }

  protected update(ticket: DeveloperTicket, action: TicketAction): void {
    this.busy.set(true);
    this.error.set('');
    this.api.review(ticket.id, action).subscribe({
      next: (updated) => {
        this.replaceTicket(updated);
        this.busy.set(false);
      },
      error: (response) => {
        this.busy.set(false);
        this.error.set(response.error?.message || 'Could not update this ticket.');
      },
    });
  }

  protected replaceTicket(updated: DeveloperTicket): void {
    this.tickets.update((rows) => rows.map((row) => row.id === updated.id ? updated : row));
  }

  protected retryable(ticket: DeveloperTicket): boolean {
    return ticket.status === 'needs_attention' ||
      (ticket.status === 'working' && Date.now() - new Date(ticket.updated_at).getTime() > 45 * 60_000);
  }

  protected download(ticket: DeveloperTicket): void {
    this.api.screenshot(ticket.id).subscribe({
      next: (blob) => {
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        const extension = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[blob.type] ?? 'png';
        link.href = url;
        link.download = `ticket-${ticket.id}.${extension}`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      },
      error: () => this.error.set('Could not download the screenshot.'),
    });
  }
}
