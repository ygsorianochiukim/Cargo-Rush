import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { TicketConversation } from './ticket-conversation';
import { DeveloperTicket, TicketMessage, TicketService } from './ticket.service';

it('shows the agent question and sends a reply to the same ticket', () => {
  vi.useFakeTimers();
  let fixture;
  try {
    const timestamp = '2026-12-02T12:00:00Z';
    const ticket: DeveloperTicket = {
      id: 'ticket', title: 'Trip dates', description: 'Wrong date', page: '/trips',
      reporter_name: 'Reporter', has_screenshot: false, status: 'awaiting_reply', accepts_replies: true,
      pr_number: null, pr_status: null, pr_url: null, agent_summary: 'The date is ambiguous.',
      created_at: timestamp, updated_at: timestamp,
    };
    const question: TicketMessage = {
      id: 1, author: 'agent', author_name: 'Developer agent',
      body: 'Which date should the filter use?', created_at: timestamp,
    };
    const reply = vi.fn((id: string, body: string) => of<TicketMessage>({
      id: 2, author: 'reporter', author_name: id, body, created_at: timestamp,
    }));
    TestBed.configureTestingModule({
      providers: [{ provide: TicketService, useValue: {
        conversation: () => of({ ticket, messages: [question], before: null }),
        reply,
      } }],
    });
    fixture = TestBed.createComponent(TicketConversation);
    fixture.componentRef.setInput('ticket', ticket);
    fixture.detectChanges();
    vi.advanceTimersByTime(1);
    fixture.detectChanges();
    const panel: HTMLElement = fixture.nativeElement;
    expect(panel.textContent).toContain(question.body);
    const textarea = panel.querySelector('textarea')!;
    textarea.value = 'Use the delivery date.';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    panel.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    fixture.detectChanges();
    expect(reply).toHaveBeenCalledWith(ticket.id, 'Use the delivery date.');
    expect(panel.textContent).toContain('Use the delivery date.');
  } finally {
    fixture?.destroy();
    vi.useRealTimers();
  }
});
