import { Injectable, inject } from '@angular/core';

import { ApiService } from '../../services/shared/api.service';

export interface DeveloperTicket {
  id: string;
  title: string;
  description: string;
  page: string;
  reporter_name: string;
  has_screenshot: boolean;
  status: 'queued' | 'working' | 'needs_attention' | 'review' | 'merged' | 'closed' | 'resolved';
  pr_number: number | null;
  pr_status: string | null;
  pr_url: string | null;
  agent_summary: string | null;
  created_at: string;
  updated_at: string;
}

export type TicketAction = 'retry' | 'resolve' | 'reopen';

@Injectable({ providedIn: 'root' })
export class TicketService {
  private readonly api = inject(ApiService);

  list(all: boolean, page: number) {
    return this.api.envelope<DeveloperTicket[]>(all ? 'developer-tickets/all' : 'developer-tickets', { page });
  }

  report(data: FormData) {
    return this.api.postForm<DeveloperTicket>('developer-tickets', data);
  }

  screenshot(id: string) {
    return this.api.blob(`developer-tickets/${id}/screenshot`);
  }

  review(id: string, action: TicketAction) {
    return this.api.patch<DeveloperTicket>(`developer-tickets/${id}`, { action });
  }
}
