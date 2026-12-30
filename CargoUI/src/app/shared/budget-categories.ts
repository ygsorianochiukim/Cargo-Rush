import { afterNextRender, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject, Injector, input, model, signal, viewChild } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { finalize } from 'rxjs';
import { accountLabels, BudgetCategories, CashFlowSource } from '../models/finance/cash-flow-source.model';
import { ApiService } from '../services/shared/api.service';
import { Field } from './field';

const path = 'finance/budget-categories';

// Read a fresh list whenever the editor or a dropdown opens.
function categoryList() {
  const api = inject(ApiService);
  const destroy = inject(DestroyRef);
  const categories = signal<BudgetCategories | null>(null);
  const failed = signal(false);
  function load() {
    failed.set(false);
    api.get<BudgetCategories>(path).pipe(takeUntilDestroyed(destroy)).subscribe({
      next: result => categories.set(result),
      error: () => failed.set(true),
    });
  }
  load();
  return { categories, failed, load };
}

@Component({
  selector: 'app-budget-subcategory',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Field],
  template: `
    @let account = source();
    @let categories = list.categories();
    <app-field [label]="account ? labels[account] + ' Subcategory' : 'Destination Subcategory'" [required]="required()" [error]="error()">
      <select #select class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm disabled:opacity-60"
        [required]="required()" [disabled]="disabled() || !account || !categories"
        [value]="value()" (change)="value.set(select.value)">
        <option value="">{{ !account ? 'Choose an account first' : list.failed() ? 'Unavailable' : categories ? 'Choose a subcategory' : 'Loading…' }}</option>
        @if (account && categories) {
          @if (value() && !categories[account].includes(value())) {
            <option [value]="value()" selected>{{ value() }} (recorded)</option>
          }
          @for (name of categories[account]; track name) {
            <option [value]="name" [selected]="name === value()">{{ name }}</option>
          }
        }
      </select>
    </app-field>
    @if (list.failed()) {
      <p role="alert" class="mt-1 text-xs text-cr-red">Could not load subcategories.
        <button type="button" class="underline" (click)="list.load()">Retry</button>
      </p>
    }
  `,
})
export class BudgetSubcategoryField {
  readonly source = input.required<CashFlowSource | ''>();
  protected readonly labels = accountLabels;
  readonly error = input<string | null>(null);
  readonly required = input(true);
  readonly disabled = input(false);
  readonly value = model('');
  protected readonly list = categoryList();
}

@Component({
  selector: 'app-budget-category-editor',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Field],
  host: { class: 'block @container' },
  template: `
    @if (list.categories(); as categories) {
      <p class="mb-3 text-sm text-cr-ink-muted">The main account holds the funds. Subcategories show what the money is for.</p>
      <div class="overflow-hidden rounded-control border border-cr-line">
        <div class="hidden grid-cols-[9rem_1fr] gap-3 bg-cr-tint/50 px-4 py-2 text-xs font-semibold text-cr-ink-muted @min-[34rem]:grid">
          <span>Main Account</span><span>Subcategories</span>
        </div>
        @for (key of accounts; track key) {
          <section class="grid grid-cols-[1fr_auto] items-center gap-3 border-cr-line px-4 py-3 first-of-type:border-0 border-t @min-[34rem]:grid-cols-[9rem_minmax(0,1fr)_auto]"
            [attr.aria-label]="labels[key]">
            <h3 class="text-sm font-semibold normal-case">{{ labels[key] }}</h3>
            <div class="col-span-full row-start-2 flex min-w-0 flex-wrap gap-1.5 @min-[34rem]:col-span-1 @min-[34rem]:row-start-auto">
              @for (name of categories[key]; track name) {
                <button type="button" class="max-w-full rounded-control bg-cr-tint/60 px-2.5 py-1.5 text-left text-[13px] break-words hover:bg-cr-tint hover:text-cr-blue"
                  [disabled]="saving()" [attr.aria-label]="'Rename ' + name + ' in ' + labels[key]"
                  (click)="edit(key, name)">{{ name }}</button>
              } @empty { <span class="text-sm text-cr-ink-muted">No subcategories yet</span> }
            </div>
            <button type="button" class="py-1.5 text-sm font-semibold text-cr-blue hover:underline" [disabled]="saving()"
              [attr.aria-label]="'Add subcategory to ' + labels[key]" (click)="edit(key)">+ Add</button>
            @if (source() === key) {
              <form class="col-span-full flex flex-wrap items-end gap-2" (submit)="$event.preventDefault(); save()">
                <app-field class="min-w-0 flex-1 basis-44" [label]="labels[key] + (previous() ? ' · Rename Subcategory' : ' · New Subcategory')">
                  <input #entry type="text" maxlength="60" required [value]="draft()" [disabled]="saving()"
                    class="h-10 w-full rounded-control border border-cr-line px-3 text-sm" (input)="draft.set(entry.value)" />
                </app-field>
                <button type="button" [disabled]="saving()" class="h-10 px-2 text-sm" (click)="source.set(null)">Cancel</button>
                <button type="submit" class="h-10 rounded-control bg-cr-blue px-4 text-sm font-semibold text-white disabled:opacity-50"
                  [disabled]="saving() || !draft().trim() || draft().trim() === previous()">{{ previous() ? 'Save' : 'Add' }}</button>
                @if (error()) { <p role="alert" class="basis-full text-sm text-cr-red">{{ error() }}</p> }
              </form>
            }
          </section>
        }
      </div>
      <p class="mt-3 text-xs text-cr-ink-muted">Select a subcategory to rename it. Past records keep their original labels.</p>
    } @else if (list.failed()) {
      <p role="alert" class="mt-3 text-sm text-cr-red">Could not load subcategories.
        <button type="button" class="underline" (click)="list.load()">Retry</button>
      </p>
    } @else { <p class="mt-3 text-sm" role="status">Loading subcategories…</p> }
  `,
})
export class BudgetCategoryEditor {
  private readonly api = inject(ApiService);
  private readonly destroy = inject(DestroyRef);
  protected readonly list = categoryList();
  protected readonly labels = accountLabels;
  protected readonly accounts = Object.keys(accountLabels) as CashFlowSource[];
  private readonly injector = inject(Injector);
  private readonly entry = viewChild<ElementRef<HTMLInputElement>>('entry');
  protected readonly source = signal<CashFlowSource | null>(null);
  protected readonly previous = signal('');
  protected readonly draft = signal('');
  readonly saving = signal(false);
  protected readonly error = signal('');

  protected edit(account: CashFlowSource, name = ''): void {
    this.source.set(account);
    this.error.set('');
    this.previous.set(name);
    this.draft.set(name);
    afterNextRender(() => this.entry()?.nativeElement.focus(), { injector: this.injector });
  }

  protected save(): void {
    const name = this.draft().trim();
    if (this.saving() || !this.source() || !name || name === this.previous()) return;
    this.saving.set(true);
    this.error.set('');
    this.api.post<BudgetCategories>(path, { source: this.source(), name, previous: this.previous() || undefined })
      .pipe(takeUntilDestroyed(this.destroy), finalize(() => this.saving.set(false))).subscribe({
        next: categories => { this.list.categories.set(categories); this.source.set(null); },
        error: response => this.error.set(response.error?.message ?? 'Could not save this subcategory.'),
      });
  }
}
