import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal, viewChild } from '@angular/core';
import { Observable, map } from 'rxjs';

import { AssetService } from '../../services/asset/asset.service';
import { ExpenseService } from '../../services/expense/expense.service';
import { IdentityService } from '../../services/identity/identity.service';
import { RateCardService } from '../../services/pricing/pricing.service';
import { SupplierService } from '../../services/supplier/supplier.service';
import { TripService } from '../../services/trip/trip.service';
import { BudgetCategoryEditor } from '../../shared/budget-categories';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';

interface CategoryRow {
  id: string;
  name: string;
  active: boolean;
  used: number | null;
  cbm?: number;
}

interface CategoryList {
  key: 'supplier' | 'expense' | 'asset' | 'trip' | 'truck-category' | 'truck-size';
  label: string;
  noun: string;
  placeholder: string;
  load: () => Observable<CategoryRow[]>;
  create: (name: string, cbm: number) => Observable<unknown>;
  maxLength?: number;
  archive?: boolean;
  update?: (id: string, changes: { name?: string; status?: string; cbm?: number }) => Observable<unknown>;
  remove?: (id: string) => Observable<unknown>;
}

@Component({
  selector: 'app-categories-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [BudgetCategoryEditor, Card, Icon],
  template: `
    <app-card heading="Categories" icon="tag" hint="The choices in the dropdowns">
      @if (lists.length === 0 && !canManageBudget) {
        <p class="cr-meta">You do not have permission to change any category list.</p>
      } @else {
        <div class="inline-flex flex-wrap rounded-control border border-cr-line p-0.5" role="tablist" aria-label="Categories">
          @for (list of lists; track list.key) {
            <button
              type="button"
              role="tab"
              class="h-9 rounded-control px-3 text-[13px] font-semibold transition-colors"
              [class]="
                !budgetOpen() && list.key === current().key
                  ? 'bg-cr-tint text-cr-blue'
                  : 'text-cr-ink-muted hover:bg-cr-tint'
              "
              [attr.aria-selected]="!budgetOpen() && list.key === current().key"
              [disabled]="busy() || budgetEditor()?.saving()"
              (click)="choose(list)"
            >
              {{ list.label }}
            </button>
          }
          @if (canManageBudget) {
            <button type="button" role="tab" [attr.aria-selected]="budgetOpen()" [disabled]="busy()"
              class="h-9 rounded-control px-3 text-[13px] font-semibold text-cr-ink-muted transition-colors hover:bg-cr-tint aria-selected:bg-cr-tint aria-selected:text-cr-blue"
              (click)="budgetOpen.set(true)">Budget Categories</button>
          }
        </div>

        @if (budgetOpen()) {
          <app-budget-category-editor class="mt-4" />
        } @else {
        <form class="mt-4 flex flex-wrap items-center gap-2" (submit)="add($event)">
          <label class="min-w-[220px] flex-1">
            <span class="sr-only">New category name</span>
            <input
              #name
              type="text"
              [maxLength]="current().maxLength ?? 60"
              [placeholder]="current().placeholder"
              class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none"
              [value]="draft()"
              (input)="draft.set(name.value)"
            />
          </label>
          @if (current().key === 'truck-size') {
            <input #capacity type="number" min="1" max="200" step="1" required aria-label="Capacity (CBM)"
              placeholder="Capacity (CBM)" [value]="draftCbm()" (input)="draftCbm.set(capacity.value)"
              class="h-10 w-36 rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none" />
          }
          <button
            type="submit"
            class="inline-flex h-10 items-center gap-1 rounded-control bg-cr-blue px-4 text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60"
            [disabled]="busy() || loading() || loadFailed() || draft().trim() === '' || (current().key === 'truck-size' && !validCbm(draftCbm()))"
          >
            <app-icon name="plus" [size]="16" />
            {{ current().key === 'truck-size' ? 'Add size' : 'Add category' }}
          </button>
        </form>

        @if (notice(); as message) {
          <p [attr.role]="noticeIsError() ? 'alert' : 'status'" class="mt-3 text-[12px] font-medium" [class]="noticeTone()">
            {{ message }}
          </p>
        }

        @if (current().archive) {
          <button type="button" class="mt-3 rounded-control border border-cr-line px-3 py-1.5 text-xs font-semibold text-cr-blue hover:bg-cr-tint"
            [attr.aria-pressed]="showArchived()" (click)="showArchived.set(!showArchived())">
            {{ showArchived() ? 'Show active categories' : 'Show archived categories' }}
          </button>
        }

        @if (loadFailed()) {
          <div role="alert" class="mt-4 flex flex-wrap items-center gap-3 rounded-control border border-cr-line px-4 py-3 text-sm">
            <p class="text-cr-red">Could not load {{ current().label.toLowerCase() }}.</p>
            <button type="button" class="font-semibold text-cr-blue hover:underline" (click)="reload()">Retry</button>
          </div>
        } @else {
        <ul class="mt-4 divide-y divide-cr-line rounded-control border border-cr-line">
          @for (row of displayedRows(); track row.id) {
            <li class="flex flex-wrap items-center gap-3 px-4 py-2.5">
              @if (editing() === row.id) {
                <input
                  #rename
                  type="text"
                  maxlength="60"
                  class="h-9 min-w-[180px] flex-1 rounded-control border border-cr-blue bg-cr-surface px-3 text-[14px] focus:outline-none"
                  [value]="row.name"
                  [attr.aria-label]="'Rename ' + row.name"
                  (keydown.enter)="saveDetails(row, rename.value)"
                  (keydown.escape)="editing.set(null)"
                />
                @if (row.cbm !== undefined) {
                  <input #editCapacity type="number" min="1" max="200" step="1"
                    [attr.aria-label]="'Capacity (CBM) for ' + row.name" [value]="editingCbm()"
                    (input)="editingCbm.set(editCapacity.value)" (keydown.enter)="saveDetails(row, rename.value)"
                    (keydown.escape)="editing.set(null)"
                    class="h-9 w-32 rounded-control border border-cr-line bg-cr-surface px-3 text-sm focus:border-cr-blue focus:outline-none" />
                }
                <button
                  type="button"
                  class="text-[12px] font-semibold text-cr-blue hover:underline"
                  [disabled]="busy()"
                  (click)="saveDetails(row, rename.value)"
                >
                  Save
                </button>
                <button
                  type="button"
                  class="text-[12px] font-semibold text-cr-ink-muted hover:underline"
                  (click)="editing.set(null)"
                >
                  Cancel
                </button>
              } @else {
                <div class="min-w-0 flex-1">
                  <span class="text-[14px] font-semibold" [class.text-cr-ink-muted]="!row.active">
                    {{ row.name }}
                  </span>
                  <span class="cr-meta ml-2">
                    @if (!row.active) {
                      {{ current().archive ? 'Archived' : 'Off' }}
                    }
                    @if (row.cbm !== undefined) {
                      {{ row.cbm }} CBM
                    }
                    @if (row.used !== null) {
                      {{ row.used }} {{ current().noun }}{{ row.used === 1 ? '' : 's' }}
                    }
                  </span>
                </div>
                @if (current().archive) {
                  @if (current().key !== 'trip') {
                    <button type="button" class="text-xs font-semibold text-cr-blue hover:underline disabled:opacity-60"
                      [disabled]="busy()" [attr.aria-label]="'Edit ' + row.name" (click)="startEditing(row)">Edit</button>
                  }
                  <button type="button" class="text-xs font-semibold text-cr-blue hover:underline disabled:opacity-60"
                    [disabled]="busy()" [attr.aria-label]="(row.active ? 'Archive ' : 'Restore ') + row.name"
                    (click)="toggle(row)">{{ row.active ? 'Archive' : 'Restore' }}</button>
                } @else if (current().update && current().remove) {
                <div class="flex items-center gap-3">
                  <button
                    type="button"
                    class="text-[12px] font-semibold text-cr-blue hover:underline disabled:opacity-60"
                    [disabled]="busy()"
                    (click)="startEditing(row)"
                  >
                    Rename
                  </button>
                  <button
                    type="button"
                    class="text-[12px] font-semibold text-cr-ink-muted hover:underline disabled:opacity-60"
                    [disabled]="busy()"
                    (click)="toggle(row)"
                  >
                    {{ row.active ? 'Switch off' : 'Switch on' }}
                  </button>
                  <button
                    type="button"
                    class="text-[12px] font-semibold text-cr-red hover:underline disabled:opacity-60"
                    [disabled]="busy()"
                    [attr.aria-label]="'Delete ' + row.name"
                    (click)="remove(row)"
                  >
                    Delete
                  </button>
                </div>
                }
              }
            </li>
          } @empty {
            <li class="cr-meta px-4 py-3">
              {{ loading() ? 'Loading…' : showArchived() ? 'No archived categories.' : 'No categories yet. Add the first one above.' }}
            </li>
          }
        </ul>
        }

        @if (current().update && current().remove) {
          <p class="cr-meta mt-2">
            Switched-off categories stop appearing in the dropdowns; records already filed under them
            keep their label. Deleting one that is in use switches it off instead.
          </p>
        }
        }
      }
    </app-card>
  `,
})
export class CategoriesCard {
  private readonly suppliers = inject(SupplierService);
  private readonly expenses = inject(ExpenseService);
  private readonly assets = inject(AssetService);
  private readonly trips = inject(TripService);
  private readonly rateCard = inject(RateCardService);
  private readonly identity = inject(IdentityService);
  protected readonly canManageBudget = this.identity.has('finance.manage') || this.identity.has('expenses.manage');
  protected readonly budgetEditor = viewChild(BudgetCategoryEditor);

  protected readonly lists: CategoryList[] = [
    ...(this.identity.has('suppliers.manage')
      ? [
          {
            key: 'supplier' as const,
            label: 'Supplier categories',
            noun: 'supplier',
            placeholder: 'GARAGE, MALL, SUPPLIER, FOODS…',
            load: () =>
              this.suppliers.categories().pipe(
                map((rows) =>
                  rows.map((c) => ({
                    id: c.id,
                    name: c.name,
                    active: c.status === 'active',
                    used: c.suppliers_count ?? null,
                  })),
                ),
              ),
            create: (name: string) => this.suppliers.createCategory({ name }),
            update: (id: string, changes: { name?: string; status?: string }) =>
              this.suppliers.updateCategory(id, changes),
            remove: (id: string) => this.suppliers.removeCategory(id),
          },
        ]
      : []),
    ...(this.identity.has('expenses.manage')
      ? [
          {
            key: 'expense' as const,
            label: 'Expense categories',
            noun: 'expense',
            placeholder: 'Food, Lodging, Repairs…',
            load: () =>
              this.expenses.categories().pipe(
                map((rows) =>
                  rows.map((c) => ({
                    id: c.id,
                    name: c.name,
                    active: c.status === 'active',
                    used: (c as { expense_count?: number }).expense_count ?? null,
                  })),
                ),
              ),
            create: (name: string) => this.expenses.createCategory({ name }),
            update: (id: string, changes: { name?: string; status?: string }) =>
              this.expenses.updateCategory(id, changes as never),
            remove: (id: string) => this.expenses.removeCategory(id),
          },
        ]
      : []),
    ...(this.identity.has('assets.manage')
      ? [
          {
            key: 'asset' as const,
            label: 'Asset categories',
            noun: 'asset',
            placeholder: 'IT EQUIPMENT, TOOLS, FURNITURE…',
            load: () =>
              this.assets.categories().pipe(
                map((rows) =>
                  rows.map((c) => ({
                    id: c.id,
                    name: c.name,
                    active: c.status === 'active',
                    used: c.assets_count ?? null,
                  })),
                ),
              ),
            create: (name: string) => this.assets.createCategory({ name }),
            update: (id: string, changes: { name?: string; status?: string }) =>
              this.assets.updateCategory(id, changes),
            remove: (id: string) => this.assets.removeCategory(id),
          },
        ]
      : []),
    ...(this.identity.has('company.manage')
      ? [{
          key: 'trip' as const,
          label: 'Trip categories',
          noun: 'trip',
          placeholder: 'e.g. Returns',
          maxLength: 48,
          archive: true,
          load: () => this.trips.categoryCatalog().pipe(
            map((rows) => rows.map(({ name, archived }) => ({ id: name, name, active: !archived, used: null }))),
          ),
          create: (name: string) => this.trips.addCategory(name),
          update: (name: string, changes: { status?: string }) => this.trips.setCategoryArchived(name, changes.status === 'inactive'),
        }]
      : []),
    ...(this.identity.has('pricing.manage') ? [
      {
        key: 'truck-category' as const,
        label: 'Truck categories',
        noun: 'truck',
        placeholder: 'e.g. Flatbed',
        archive: true,
        load: () => this.rateCard.truckCategories().pipe(map(({ data }) => data.map((category) => ({
          id: category.id,
          name: category.name,
          active: category.status === 'active',
          used: category.vehicle_count ?? null,
        })))),
        create: (name: string) => this.rateCard.createCategory({ name }),
        update: (id: string, changes: { name?: string; status?: string }) => this.rateCard.updateCategory(id, changes),
      },
      {
        key: 'truck-size' as const,
        label: 'Truck sizes',
        noun: 'truck',
        placeholder: 'e.g. 10 Wheeler',
        archive: true,
        load: () => this.rateCard.truckSizes().pipe(map(({ data }) => data.map((size) => ({
          id: size.id,
          name: size.name,
          cbm: size.cbm,
          active: size.status === 'active',
          used: size.vehicle_count ?? null,
        })))),
        create: (name: string, cbm: number) => this.rateCard.createSize({ name, cbm }),
        update: (id: string, changes: { name?: string; status?: string; cbm?: number }) => this.rateCard.updateSize(id, changes),
      },
    ] : []),
  ];

  protected readonly budgetOpen = signal(this.canManageBudget && !this.lists.length);
  protected readonly current = signal<CategoryList>(this.lists[0]);
  protected readonly rows = signal<CategoryRow[]>([]);
  protected readonly showArchived = signal(false);
  protected readonly displayedRows = computed(() => this.current()?.archive
    ? this.rows().filter((row) => row.active !== this.showArchived())
    : this.rows());
  protected readonly loading = signal(true);
  protected readonly loadFailed = signal(false);
  protected readonly busy = signal(false);
  protected readonly draft = signal('');
  protected readonly draftCbm = signal('');
  protected readonly editing = signal<string | null>(null);
  protected readonly editingCbm = signal('');

  protected readonly notice = signal<string | null>(null);
  protected readonly noticeIsError = signal(false);
  protected readonly noticeTone = computed(() =>
    this.noticeIsError() ? 'text-cr-red' : 'text-cr-green',
  );

  constructor() {
    if (this.lists.length > 0) this.reload();
  }

  protected choose(list: CategoryList): void {
    this.budgetOpen.set(false);
    if (list.key === this.current().key) return;

    this.current.set(list);
    this.showArchived.set(false);
    this.editing.set(null);
    this.draft.set('');
    this.draftCbm.set('');
    this.say(null);
    this.reload();
  }

  protected add(event: Event): void {
    event.preventDefault();

    const name = this.draft().trim();

    const list = this.current();
    if (name === '' || this.busy() || this.loading() || this.loadFailed()
      || (list.key === 'truck-size' && !this.validCbm(this.draftCbm()))) return;

    this.run(list.create(name, Number(this.draftCbm())), `Added ${name}.`, () => {
      this.draft.set('');
      this.draftCbm.set('');
      this.showArchived.set(false);
    });
  }

  protected validCbm(value: string): boolean {
    const cbm = Number(value);
    return Number.isInteger(cbm) && cbm >= 1 && cbm <= 200;
  }

  protected startEditing(row: CategoryRow): void {
    this.editing.set(row.id);
    this.editingCbm.set(row.cbm?.toString() ?? '');
  }

  protected saveDetails(row: CategoryRow, value: string): void {
    if (this.busy()) return;
    const name = value.trim();
    const cbm = row.cbm === undefined ? undefined : Number(this.editingCbm());

    if (name === '' || (name === row.name && cbm === row.cbm)) {
      this.editing.set(null);

      return;
    }

    if (cbm !== undefined && !this.validCbm(this.editingCbm())) {
      this.say('Enter a whole capacity from 1 to 200 CBM.', true);
      return;
    }

    const update = this.current().update;
    if (!update) return;
    this.run(update(row.id, { name, ...(cbm === undefined ? {} : { cbm }) }),
      name === row.name ? `Updated ${name}.` : `Renamed to ${name}.`, () => this.editing.set(null),
    );
  }

  protected toggle(row: CategoryRow): void {
    const update = this.current().update;
    if (!update) return;
    this.run(
      update(row.id, { status: row.active ? 'inactive' : 'active' }),
      this.current().archive
        ? `${row.active ? 'Archived' : 'Restored'} ${row.name}.`
        : row.active ? `${row.name} is switched off.` : `${row.name} is back on.`,
    );
  }

  protected remove(row: CategoryRow): void {
    const list = this.current();
    if (!list.remove) return;

    this.busy.set(true);
    this.say(null);

    list.remove(row.id).subscribe({
      next: () => {
        this.busy.set(false);
        this.reload((rows) =>
          this.say(
            rows.some((r) => r.id === row.id)
              ? `${row.name} has ${list.noun}s filed under it, so it was switched off instead.`
              : `Deleted ${row.name}.`,
          ),
        );
      },
      error: (error: HttpErrorResponse) => this.fail(error),
    });
  }

  private run(request: Observable<unknown>, success: string, then?: () => void): void {
    this.busy.set(true);
    this.say(null);

    request.subscribe({
      next: () => {
        this.busy.set(false);
        then?.();
        this.say(success);
        this.reload();
      },
      error: (error: HttpErrorResponse) => this.fail(error),
    });
  }

  protected reload(then?: (rows: CategoryRow[]) => void): void {
    const list = this.current();

    this.loading.set(true);
    this.loadFailed.set(false);
    this.rows.set([]);

    list.load().subscribe({
      next: (rows) => {
        if (list.key !== this.current().key) return;

        this.rows.set(rows);
        this.loading.set(false);
        then?.(rows);
      },
      error: () => {
        if (list.key !== this.current().key) return;
        this.loading.set(false);
        this.loadFailed.set(true);
      },
    });
  }

  private fail(error: HttpErrorResponse): void {
    this.busy.set(false);

    const errors = error.error?.errors as Record<string, string[]> | undefined;

    this.say(
      (errors && Object.values(errors)[0]?.[0]) ??
        error.error?.message ??
        'Could not save that. Check the connection and try again.',
      true,
    );
  }

  private say(message: string | null, isError = false): void {
    this.notice.set(message);
    this.noticeIsError.set(isError);
  }
}
