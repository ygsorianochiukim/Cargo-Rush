import { ChangeDetectionStrategy, Component, computed, inject, linkedSignal, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, debounceTime, distinctUntilChanged, map, of, startWith, switchMap } from 'rxjs';

import { Asset, AssetLogRow, Custodian } from '../../models/asset/asset.model';
import { AssetService } from '../../services/asset/asset.service';
import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { ErrorState } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';
import { TableSearch } from '../../shared/table-search';
import { AssetActivityChart } from './asset-activity-chart';
import { AssetTurnoverDialog } from './asset-turnover-dialog';

const CONTROL =
  'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] focus:border-cr-blue focus:outline-none';

const CONDITION_LABEL: Record<string, string> = { good: 'Good', fair: 'Fair', damaged: 'Damaged' };

const LOADING = { rows: null, activity: null, total: 0, failed: false };

@Component({
  selector: 'app-asset-reassignment',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AssetActivityChart, AssetTurnoverDialog, Card, DataTable, ErrorState, Field, TablePager, TableSearch],
  template: `
    @if (canManage) {
      <app-card
        heading="New re-assignment"
        icon="route"
        hint="Hand an asset to someone, or take it back"
      >
        <div class="flex flex-wrap items-end gap-3">
          <div class="min-w-[260px] flex-1">
            <app-field label="Asset">
              <select
                [class]="control"
                [value]="picked()"
                (change)="picked.set($any($event.target).value)"
              >
                <option value="">Choose an asset…</option>
                @for (a of assets(); track a.id) {
                  <option [value]="a.id">
                    {{ a.tag ? a.tag + ' · ' : '' }}{{ a.name }} —
                    {{ a.custodian_name ?? 'In stock' }}
                  </option>
                }
              </select>
            </app-field>
          </div>
          <button
            type="button"
            class="h-10 rounded-control bg-cr-blue px-4 text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60"
            [disabled]="!picked()"
            (click)="start()"
          >
            Re-assign
          </button>
        </div>
      </app-card>
    }

    <div class="mt-4">
      <app-card heading="Re-assignment history" icon="clipboard" [padded]="false">
        <div class="flex flex-wrap items-end gap-3 border-b border-cr-line px-4 py-3">
          <app-field label="From">
            <input
              type="date"
              [class]="control"
              [value]="from()"
              (change)="from.set($any($event.target).value)"
            />
          </app-field>
          <app-field label="TO">
            <input
              type="date"
              [class]="control"
              [value]="to()"
              (change)="to.set($any($event.target).value)"
            />
          </app-field>
          <div class="min-w-[220px]">
            <app-field label="Person">
              <select
                [class]="control"
                [value]="employee()"
                (change)="employee.set($any($event.target).value)"
              >
                <option value="">Everyone</option>
                @for (p of people(); track p.value) {
                  <option [value]="p.value">{{ p.label }}</option>
                }
              </select>
            </app-field>
          </div>
        </div>

        @let result = history();
        @if (result.failed) {
          <app-error-state message="Could not load the history." (retry)="loadLog()" />
        } @else {
          <div class="border-b border-cr-line p-4 sm:px-5">
            @if (result.activity; as activity) {
              <app-asset-activity-chart [activity]="activity" />
            } @else {
              <p class="text-sm text-cr-ink-muted">
                {{ result.rows ? 'Asset movement totals are unavailable.' : 'Loading asset movements…' }}
              </p>
            }
          </div>
          <app-table-search class="px-4 py-3" label="Search movements" placeholder="Search asset or person…"
            [maxLength]="120" [value]="term()" (valueChange)="term.set($event)" />
          <app-data-table
            [columns]="columns"
            [rows]="result.rows"
            [paginated]="false"
            [searchable]="false"
            [minWidth]="960"
            emptyIcon="route"
            [emptyTitle]="term() ? 'No matching movements' : 'No re-assignments in this range'"
            emptyBody="Every hand-over and return is recorded here with the date, condition and who recorded it."
          />
          @if (result.total) {
            <app-table-pager [total]="result.total" [index]="pageIndex()" [size]="pageSize()"
              (indexChange)="pageIndex.set($event)" (sizeChange)="pageSize.set($event)" />
          }
        }
      </app-card>
    </div>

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
export class AssetReassignmentPage {
  private readonly api = inject(AssetService);
  private readonly identity = inject(IdentityService);
  private readonly reload = signal(0);

  protected readonly canManage = this.identity.has('assets.manage');
  protected readonly control = CONTROL;

  protected readonly assets = signal<Asset[]>([]);
  protected readonly people = signal<Custodian[]>([]);
  protected readonly picked = signal('');
  protected readonly turning = signal<Asset | null>(null);

  protected readonly from = signal('');
  protected readonly to = signal('');
  protected readonly employee = signal('');

  private readonly byId = computed(() => new Map(this.assets().map((a) => [a.id, a])));

  protected readonly term = signal('');
  protected readonly pageSize = signal(5);
  private readonly search = toSignal(toObservable(this.term).pipe(
    map(value => value.trim()), debounceTime(250), distinctUntilChanged(),
  ), { initialValue: '' });
  private readonly filters = computed(() => ({
    reload: this.reload(),
    from: this.from() || undefined,
    to: this.to() || undefined,
    employee_id: this.employee() || undefined,
    search: this.search() || undefined,
    per_page: this.pageSize(),
  }));
  protected readonly pageIndex = linkedSignal({ source: this.filters, computation: () => 0 });
  protected readonly history = toSignal(toObservable(computed(() => ({
    ...this.filters(), page: this.pageIndex() + 1,
  }))).pipe(
    switchMap(({ reload, ...query }) => this.api.log(query).pipe(
      map((result) => ({ ...result, failed: false })),
      startWith(LOADING),
      catchError(() => of({ ...LOADING, failed: true })),
    )),
  ), { initialValue: LOADING });

  protected readonly columns: Column<AssetLogRow>[] = [
    { label: 'Date', value: (r) => fmt.date(r.turned_over_on) },
    { label: 'Asset', kind: 'strong', value: (r) => r.asset_name, sub: (r) => r.asset_tag },
    { label: 'From', value: (r) => r.from_name ?? 'Stock' },
    { label: 'To', value: (r) => r.to_name ?? 'Stock' },
    { label: 'Condition', value: (r) => CONDITION_LABEL[r.condition] ?? r.condition },
    { label: 'Status after', kind: 'status', status: (r) => r.status },
    { label: 'Note', kind: 'muted', value: (r) => r.note, sub: (r) => r.recorded_by_name },
  ];

  constructor() {
    this.loadAssets();
    this.api.custodians().subscribe((rows) => this.people.set(rows));
  }

  protected loadLog(): void {
    this.reload.update((value) => value + 1);
  }

  private loadAssets(): void {
    if (!this.canManage) return;

    allPages(page => this.api.list({ ...page, status: ['assigned', 'available', 'maintenance'] }))
      .subscribe(rows => this.assets.set(rows));
  }

  protected start(): void {
    const asset = this.byId().get(this.picked());
    if (asset) this.turning.set(asset);
  }

  protected turnedOver(): void {
    this.turning.set(null);
    this.picked.set('');
    this.loadLog();
    this.loadAssets();
  }
}
