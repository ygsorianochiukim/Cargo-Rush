import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';

import { Asset, AssetCustodianLine, AssetReport, Custodian } from '../../models/asset/asset.model';
import { AssetService } from '../../services/asset/asset.service';
import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { BarRow, BarRows } from '../../shared/bar-rows';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';
import { ErrorState } from '../../shared/states';
import { TableView } from '../../shared/table-view';
import { AssetTurnoverDialog } from './asset-turnover-dialog';

const CONDITION_LABEL: Record<string, string> = { good: 'Good', fair: 'Fair', damaged: 'Damaged' };

const STATUS_GROUPS = [
  { key: 'assigned', label: 'Issued', color: 'bg-cr-blue' },
  { key: 'available', label: 'In stock', color: 'bg-cr-success' },
  { key: 'maintenance', label: 'Under repair', color: 'bg-cr-warning' },
  { key: 'inactive', label: 'Retired / lost', color: 'bg-cr-red' },
] as const;

@Component({
  selector: 'app-asset-monitoring',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AssetTurnoverDialog, BarRows, Card, DataTable, ErrorState, Modal, TableView],
  template: `
    <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
      @for (tile of tiles(); track tile.label) {
        <div class="rounded-card bg-cr-surface p-4 shadow-card ring-1 ring-cr-line/60">
          <p class="cr-meta">{{ tile.label }}</p>
          <p class="cr-num mt-2 wrap-anywhere text-[clamp(16px,5vw,24px)] leading-none font-semibold">{{ tile.value }}</p>
        </div>
      }
    </div>

    @if (!failed() && report(); as current) {
      <div class="mb-4 grid gap-4 lg:grid-cols-2">
        <app-card heading="Current asset status" icon="gauge">
          @if (current.totals.count) {
            <p class="mb-3 text-sm text-cr-ink-muted">
              <strong class="cr-num text-cr-ink">{{ current.totals.assigned }}</strong>
              of {{ current.totals.count }} assets issued
            </p>
            <div class="flex h-4 overflow-hidden rounded-full bg-cr-line" aria-hidden="true">
              @for (status of statuses; track status.key) {
                <span
                  [class]="status.color"
                  [style.width.%]="(current.totals[status.key] / current.totals.count) * 100"
                ></span>
              }
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3">
              @for (status of statuses; track status.key) {
                <div class="flex items-center gap-2 text-sm">
                  <dt class="flex min-w-0 items-center gap-2 text-cr-ink-muted">
                    <span class="size-2 shrink-0 rounded-full" [class]="status.color" aria-hidden="true"></span>
                    {{ status.label }}
                  </dt>
                  <dd class="cr-num ml-auto font-semibold">{{ current.totals[status.key] }}</dd>
                </div>
              }
            </dl>
          } @else {
            <p class="text-sm text-cr-ink-muted">No assets on the register.</p>
          }
        </app-card>

        <app-card heading="Assets held by custodian" icon="profile" hint="Top 5 by count">
          @if (custodianBars().length) {
            <app-bar-rows [bars]="custodianBars()" align="top" />
          } @else {
            <p class="text-sm text-cr-ink-muted">Nobody currently holds an asset.</p>
          }
        </app-card>
      </div>
    }

    <app-card heading="Who holds what" icon="profile" [padded]="false">
      @if (failed()) {
        <app-error-state message="Could not load custodians." (retry)="load()" />
      } @else {
        <app-data-table
          [pageSize]="5"
          [columns]="columns"
          [rows]="report()?.by_custodian ?? null"
          [minWidth]="820"
          searchPlaceholder="Search people…"
          rowAction="See their assets"
          emptyIcon="profile"
          emptyTitle="Nobody holds an asset yet"
          emptyBody="Issue an asset to someone from Asset List or Asset Re-assignment and they appear here."
          (open)="openPerson($any($event))"
        />
      }
    </app-card>

    @if (person(); as p) {
      <app-modal
        [open]="true"
        [title]="p.name" [preserveHeadingCase]="true"
        [subtitle]="
          (p.position ?? 'Custodian') + ' · ' + p.count + ' item' + (p.count === 1 ? '' : 's')
        "
        icon="profile"
        size="lg"
        (closed)="person.set(null)"
      >
        @if (held() === null) {
          <p class="text-[13px] text-cr-ink-muted">Loading…</p>
        } @else if (held()!.length === 0) {
          <p class="text-[13px] text-cr-ink-muted">They no longer hold anything.</p>
        } @else {
          <app-table-view #items [rows]="held()" [pageSize]="5"
            [fields]="['tag', 'name', 'category_name', 'condition', 'assigned_on']" label="Search held assets">
            <ul class="divide-y divide-cr-line rounded-control border border-cr-line">
              @for (a of items.page(); track a.id) {
                <li class="flex flex-wrap items-center gap-3 px-3 py-2 text-[13px]">
                  <div class="min-w-0 flex-1 basis-32 wrap-anywhere">
                    <p class="font-semibold">{{ a.tag ? a.tag + ' · ' : '' }}{{ a.name }}</p>
                    <p class="text-[12px] text-cr-ink-muted">
                      {{ a.category_name ?? 'Uncategorised' }} · {{ condition(a.condition) }}
                      @if (a.assigned_on) {
                        · since {{ date(a.assigned_on) }}
                      }
                    </p>
                  </div>
                  <span class="cr-num flex-none">{{
                    a.cost_cents === null ? '—' : money(a.cost_cents)
                  }}</span>
                  @if (canManage) {
                    <button
                      type="button"
                      class="h-8 flex-none rounded-control border border-cr-line px-3 text-[12px] font-semibold hover:bg-cr-tint"
                      (click)="turning.set(a)"
                    >
                      Re-assign
                    </button>
                  }
                </li>
              }
            </ul>
          </app-table-view>
        }
      </app-modal>
    }

    @if (turning(); as asset) {
      <app-asset-turnover-dialog
        [asset]="asset"
        [people]="people()"
        (saved)="turnedOver()"
        (closed)="turning.set(null)"
      />
    }
  `,
})
export class AssetMonitoringPage {
  private readonly assets = inject(AssetService);
  private readonly identity = inject(IdentityService);

  protected readonly canManage = this.identity.has('assets.manage');
  protected readonly statuses = STATUS_GROUPS;

  protected readonly report = signal<AssetReport | null>(null);
  protected readonly failed = signal(false);
  protected readonly person = signal<AssetCustodianLine | null>(null);
  protected readonly held = signal<Asset[] | null>(null);
  protected readonly turning = signal<Asset | null>(null);
  protected readonly people = signal<Custodian[]>([]);

  protected readonly custodianBars = computed<BarRow[]>(() => {
    const people = [...(this.report()?.by_custodian ?? [])].sort((a, b) => b.count - a.count).slice(0, 5);
    const max = people[0]?.count || 1;

    return people.map((person) => ({
      key: person.employee_id,
      label: person.name,
      value: String(person.count),
      pct: (person.count / max) * 100,
      tone: 'income',
      rows: [
        { label: 'Value held', value: fmt.pesos(person.cost_cents) },
        { label: 'Damaged', value: String(person.damaged) },
      ],
    }));
  });

  protected readonly tiles = computed(() => {
    const r = this.report();
    const people = r?.by_custodian ?? [];

    return [
      { label: 'Custodians', value: r ? String(people.length) : '—' },
      { label: 'Items Issued', value: r ? String(r.totals.assigned) : '—' },
      {
        label: 'Value Issued',
        value: r ? fmt.pesos(people.reduce((sum, p) => sum + p.cost_cents, 0)) : '—',
      },
      {
        label: 'Damaged, Still Held',
        value: r ? String(people.reduce((sum, p) => sum + p.damaged, 0)) : '—',
      },
    ];
  });

  protected readonly columns: Column<AssetCustodianLine>[] = [
    { label: 'Custodian', kind: 'strong', value: (p) => p.name, sub: (p) => p.position },
    { label: 'Department', value: (p) => p.department },
    { label: 'Items held', kind: 'num', value: (p) => p.count },
    { label: 'Value held', kind: 'num', value: (p) => fmt.pesos(p.cost_cents) },
    { label: 'Damaged', kind: 'num', value: (p) => p.damaged },
    {
      label: 'Holding since',
      value: (p) => (p.held_since ? fmt.date(p.held_since) : null),
      date: (p) => p.held_since,
    },
  ];

  constructor() {
    this.load();

    if (this.canManage) {
      this.assets.custodians().subscribe((rows) => this.people.set(rows));
    }
  }

  protected load(): void {
    this.failed.set(false);
    this.assets.report().subscribe({
      next: (r) => this.report.set(r),
      error: () => this.failed.set(true),
    });
  }

  protected openPerson(line: AssetCustodianLine): void {
    this.person.set(line);
    this.loadHeld(line.employee_id);
  }

  protected turnedOver(): void {
    this.turning.set(null);
    this.load();

    const p = this.person();
    if (p) this.loadHeld(p.employee_id);
  }

  private loadHeld(employeeId: string): void {
    this.held.set(null);
    allPages(page => this.assets.list({ ...page, custodian_id: employeeId })).subscribe({
      next: rows => { if (this.person()?.employee_id === employeeId) this.held.set(rows); },
      error: () => { if (this.person()?.employee_id === employeeId) this.held.set([]); },
    });
  }

  protected date(value: string): string {
    return fmt.date(value);
  }

  protected money(cents: number): string {
    return fmt.pesos(cents);
  }

  protected condition(value: string): string {
    return CONDITION_LABEL[value] ?? value;
  }
}
