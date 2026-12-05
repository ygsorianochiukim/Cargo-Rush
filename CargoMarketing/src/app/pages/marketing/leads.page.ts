import { DatePipe, DecimalPipe, DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, ParamMap, Router, RouterLink } from '@angular/router';
import { Subject, finalize, map, switchMap } from 'rxjs';

import { ApiError } from '../../models/shared/envelope.model';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { monitorLeads } from './lead-monitor';
import { LeadMonitorStatus } from './lead-monitor-status';

const LEAD_STATUSES = {
  new: { label: 'New', style: 'bg-cr-tint text-cr-blue' },
  contacted: { label: 'Contacted', style: 'bg-cr-tint text-cr-blue' },
  qualified: { label: 'Qualified', style: 'bg-cr-warning-bg text-cr-warning' },
  won: { label: 'Won', style: 'bg-cr-success-bg text-cr-success' },
  lost: { label: 'Lost', style: 'bg-cr-red-bg text-cr-red' },
} as const;

type LeadStatus = keyof typeof LEAD_STATUSES;
type LeadChannel = 'website' | 'messenger' | 'manual';

interface Lead {
  id: string;
  channel: LeadChannel;
  reference: string | null;
  status: LeadStatus;
  website_form?: 'quote' | 'contact' | null;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  notes: string | null;
  source: { id: string; topic: string; plan_id: string | null } | null;
  created_at: string;
}

interface LeadForm {
  contact_name: string;
  email: string;
  phone: string;
  reference: string;
  notes: string;
  status: LeadStatus;
}

const EMPTY_LEAD: LeadForm = {
  contact_name: '',
  email: '',
  phone: '',
  reference: '',
  notes: '',
  status: 'new',
};

function asForm(lead: Lead | null): LeadForm {
  return lead
    ? {
        contact_name: lead.contact_name ?? '',
        email: lead.email ?? '',
        phone: lead.phone ?? '',
        reference: lead.reference ?? '',
        notes: lead.notes ?? '',
        status: lead.status,
      }
    : { ...EMPTY_LEAD };
}

interface Filters {
  channel: string;
  attribution: string;
  draft: string;
  page: number;
  days: number | null;
  status: string;
  search: string;
}

interface LeadList {
  status: 'ready';
  rows: Lead[];
  total: number;
  page: number;
  lastPage: number;
}

function readFilters(params: ParamMap): Filters {
  const channel = params.get('channel') ?? '';
  const attribution = params.get('attribution') ?? '';
  const draft = params.get('draft') ?? '';
  const page = Number(params.get('page'));
  const days = Number(params.get('days'));
  const status = params.get('status') ?? '';
  return {
    channel: ['website', 'messenger', 'manual'].includes(channel) ? channel : '',
    attribution: ['attributed', 'unattributed'].includes(attribution) ? attribution : '',
    draft: /^[0-7][0-9a-hjkmnp-tv-z]{25}$/i.test(draft) ? draft : '',
    page: Number.isSafeInteger(page) && page > 0 ? page : 1,
    days: [7, 30, 90].includes(days) ? days : null,
    status: Object.hasOwn(LEAD_STATUSES, status) ? status : '',
    search: (params.get('search') ?? '').trim().slice(0, 120),
  };
}

@Component({
  selector: 'app-marketing-leads',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, DecimalPipe, Field, FormsModule, LeadMonitorStatus, RouterLink],
  templateUrl: './leads.page.html',
})
export class LeadsPage {
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('leadEditor');
  private readonly retry = new Subject<void>();
  protected readonly selected = signal<Lead | null>(null);
  protected readonly form = signal<LeadForm>(asForm(null));
  protected readonly saving = signal(false);
  protected readonly saveError = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly statuses = Object.keys(LEAD_STATUSES) as LeadStatus[];
  protected readonly statusOptions = LEAD_STATUSES;
  protected readonly channelLabels: Record<LeadChannel, string> = {
    website: 'Website quote',
    messenger: 'Messenger inquiry',
    manual: 'Manual',
  };
  protected readonly filters = toSignal(this.route.queryParamMap.pipe(map(readFilters)), {
    requireSync: true,
  });
  protected readonly selectClass =
    'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm';
  protected readonly pageButton =
    'rounded-control border border-cr-line px-3 py-1.5 text-sm font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50';
  protected readonly monitor = toSignal(
    this.route.queryParamMap.pipe(
      map(readFilters),
      switchMap(({ channel, attribution, draft, page, days, status, search }) =>
        monitorLeads(
          this.document,
          () =>
            this.api
              .envelope<Lead[]>('marketing/leads', {
                channel,
                attribution,
                draft_id: draft,
                status,
                search,
                page,
                days: days ?? undefined,
                per_page: 25,
              })
              .pipe(
                map((response): LeadList => ({
                  status: 'ready',
                  rows: response.data,
                  total: Number(response.meta?.['total'] ?? 0),
                  page: Number(response.meta?.['page'] ?? page),
                  lastPage: Number(response.meta?.['last_page'] ?? 1),
                })),
              ),
          this.retry,
        ),
      ),
    ),
    { requireSync: true },
  );
  protected readonly result = computed(
    (): LeadList | { status: 'loading' | 'error' } =>
      this.monitor().data ?? { status: this.monitor().failed ? 'error' : 'loading' },
  );

  protected reload(): void {
    this.retry.next();
  }

  protected updateFilters(patch: Partial<Filters>): void {
    const { page, channel, attribution, draft, days, status, search } = {
      ...this.filters(),
      page: 1,
      ...patch,
    };
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: {
        channel: channel || null,
        attribution: attribution || null,
        draft: draft || null,
        status: status || null,
        days,
        search: search || null,
        page: page > 1 ? page : null,
      },
    });
  }

  protected openEditor(lead: Lead | null = null): void {
    this.selected.set(lead);
    this.form.set(asForm(lead));
    this.saveError.set(null);
    this.notice.set(null);
    this.dialog().nativeElement.showModal();
  }

  protected changeField<K extends keyof LeadForm>(field: K, value: LeadForm[K]): void {
    this.form.update((form) => ({ ...form, [field]: value }));
  }

  protected closeEditor(): void {
    if (!this.saving()) this.dialog().nativeElement.close();
  }

  protected preventCloseWhileSaving(event: Event): void {
    if (this.saving()) event.preventDefault();
  }

  protected save(): void {
    if (this.saving()) return;
    const lead = this.selected();
    const values = this.form();
    const previous = asForm(lead);
    const patch = Object.fromEntries(
      (Object.keys(values) as (keyof LeadForm)[])
        .filter(
          (field) =>
            (!lead || values[field].trim() !== previous[field].trim()) &&
            (field !== 'reference' || !lead || lead.channel === 'manual'),
        )
        .map((field) => [field, values[field].trim() || null]),
    );
    if (lead && Object.keys(patch).length === 0) {
      this.closeEditor();
      return;
    }

    this.saving.set(true);
    this.saveError.set(null);
    const request = lead
      ? this.api.patch<Lead>(`marketing/leads/${lead.id}`, patch)
      : this.api.post<Lead>('marketing/leads', patch);
    request
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.saving.set(false)),
      )
      .subscribe({
        next: () => {
          this.dialog().nativeElement.close();
          this.notice.set(lead ? 'Lead updated.' : 'Lead added.');
          this.reload();
        },
        error: ({ error }: { error?: ApiError }) => {
          this.saveError.set(
            Object.values(error?.errors ?? {})[0]?.[0] ??
              error?.message ??
              'The lead could not be saved.',
          );
        },
      });
  }
}
