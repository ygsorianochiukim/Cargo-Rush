import { DatePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { EMPTY, Subject, catchError, exhaustMap, merge, timer } from 'rxjs';

import { DeveloperTicket, TicketMessage, TicketService } from './ticket.service';

@Component({
  selector: 'app-ticket-conversation',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [DatePipe],
  templateUrl: './ticket-conversation.html',
})
export class TicketConversation {
  readonly ticket = input.required<DeveloperTicket>();
  readonly ticketChanged = output<DeveloperTicket>();

  private readonly api = inject(TicketService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly refresh = new Subject<void>();
  protected readonly messages = signal<TicketMessage[]>([]);
  protected readonly older = signal<number | null>(null);
  protected readonly ready = signal(false);
  protected readonly loadingOlder = signal(false);
  protected readonly sending = signal(false);
  protected readonly draft = signal('');
  protected readonly loadError = signal('');
  protected readonly replyError = signal('');
  protected readonly legacySummary = computed(() =>
    this.messages().some((message) => message.author === 'agent') ? null : this.ticket().agent_summary,
  );

  constructor() {
    merge(timer(0, 8000), this.refresh).pipe(
      exhaustMap(() => this.sending() ? EMPTY : this.api.conversation(this.ticket().id).pipe(
        catchError(() => {
          this.loadError.set('Could not refresh this conversation.');
          return EMPTY;
        }),
      )),
      takeUntilDestroyed(),
    ).subscribe((page) => {
      if (!this.ready()) this.older.set(page.before);
      this.append(page.messages);
      this.ready.set(true);
      this.loadError.set('');
      const current = this.ticket();
      if (page.ticket.status !== current.status || page.ticket.updated_at !== current.updated_at ||
          page.ticket.pr_status !== current.pr_status || page.ticket.pr_number !== current.pr_number) {
        this.ticketChanged.emit(page.ticket);
      }
    });
  }

  protected refreshThread(): void {
    this.refresh.next();
  }

  protected loadOlder(): void {
    const before = this.older();
    if (before === null || this.loadingOlder()) return;
    this.loadingOlder.set(true);
    this.api.conversation(this.ticket().id, before).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (page) => {
        this.append(page.messages);
        this.older.set(page.before);
        this.loadingOlder.set(false);
        this.loadError.set('');
      },
      error: () => {
        this.loadError.set('Could not load earlier messages.');
        this.loadingOlder.set(false);
      },
    });
  }

  protected send(event: Event): void {
    event.preventDefault();
    const text = this.draft().trim();
    if (!text || this.sending() || !this.ticket().accepts_replies) return;

    this.sending.set(true);
    this.replyError.set('');
    this.api.reply(this.ticket().id, text).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (message) => {
        this.append([message]);
        this.draft.set('');
        this.sending.set(false);
        this.refreshThread();
      },
      error: (response) => {
        this.replyError.set(response.error?.message || 'Could not send your reply.');
        this.sending.set(false);
        this.refreshThread();
      },
    });
  }

  private append(messages: TicketMessage[]): void {
    this.messages.update((current) => {
      const combined = new Map(current.map((message) => [message.id, message]));
      for (const message of messages) combined.set(message.id, message);
      return Array.from(combined.values()).sort((a, b) => a.id - b.id);
    });
  }
}
