import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, output, signal } from '@angular/core';

@Component({
  selector: 'app-search-picker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '(focusout)': 'onFocusOut($event)', '[class.relative]': 'browseOnFocus()', '[class.block]': 'browseOnFocus()' },
  template: `
    <input #search type="search" [attr.aria-label]="placeholder()" [placeholder]="placeholder()"
      class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none"
      [value]="browseOnFocus() && !focused() ? selectedLabel() || query() : query()" [disabled]="disabled()"
      (input)="query.set(search.value); focused.set(true); edited.emit()"
      (focus)="focused.set(true)" (click)="focused.set(true)" (keydown.escape)="focused.set(false)"
      (keydown.enter)="selectMatch($event)" />
    @if (!browseOnFocus() && selectedLabel(); as label) {
      <span class="mt-1.5 block text-[13px] font-semibold">{{ label }}</span>
    }
    @if (browseOnFocus() ? focused() : query().trim() || showAllOnEmpty()) {
      <div [class]="browseOnFocus() ? 'absolute inset-x-0 top-full z-30 mt-1 rounded-control border border-cr-line bg-cr-surface shadow-card' : 'mt-2'">
      @if (matches().length) {
        <ul [attr.aria-label]="resultsLabel()"
          [class.border]="!browseOnFocus()" class="max-h-44 divide-y divide-cr-line overflow-y-auto rounded-control border-cr-line">
          @for (item of matches(); track item.id) {
            <li><button type="button" class="w-full px-3 py-2 text-left text-[13px] font-semibold hover:bg-cr-tint focus-visible:bg-cr-tint"
              [disabled]="disabled()" (click)="search.focus(); choose(item.id)">{{ item.label }}</button></li>
          }
        </ul>
      } @else {
        <p role="status" [class.p-2]="browseOnFocus()" class="text-[13px] text-cr-ink-muted">No matches found.</p>
      }
      </div>
    }
  `,
})
export class SearchPicker {
  readonly items = input.required<readonly { id: string; label: string }[]>();
  readonly placeholder = input.required<string>();
  readonly resultsLabel = input.required<string>();
  readonly selectedLabel = input<string | null>(null);
  readonly disabled = input(false);
  readonly showAllOnEmpty = input(false);
  readonly browseOnFocus = input(false);
  readonly edited = output<void>();
  protected readonly focused = signal(false);

  protected onFocusOut(event: FocusEvent): void {
    if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) this.focused.set(false);
  }

  readonly active = input(true);
  readonly picked = output<string>();

  protected readonly query = linkedSignal({ source: this.active, computation: () => '' });
  protected readonly matches = computed(() => {
    const terms = this.query().trim().toLowerCase().split(/\s+/);
    return this.items().filter(({ label }) => terms.every((term) => label.toLowerCase().includes(term)));
  });

  protected selectMatch(event: Event): void {
    event.preventDefault();
    if (this.query().trim() && this.matches().length === 1) this.choose(this.matches()[0].id);
  }

  protected choose(id: string): void {
    this.focused.set(false);
    this.query.set('');
    this.picked.emit(id);
  }
}
