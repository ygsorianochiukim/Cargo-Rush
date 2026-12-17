import { ChangeDetectionStrategy, Component, computed, input, linkedSignal, output } from '@angular/core';

@Component({
  selector: 'app-search-picker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <input #search type="search" [attr.aria-label]="placeholder()" [placeholder]="placeholder()"
      class="h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none"
      [value]="query()" [disabled]="disabled()" (input)="query.set(search.value)"
      (keydown.enter)="selectMatch($event)" />
    @if (selectedLabel(); as label) {
      <span class="mt-1.5 block text-[13px] font-semibold">{{ label }}</span>
    }
    @if (query().trim() || showAllOnEmpty()) {
      @if (matches().length) {
        <ul [attr.aria-label]="resultsLabel()"
          class="mt-2 max-h-44 divide-y divide-cr-line overflow-y-auto rounded-control border border-cr-line">
          @for (item of matches(); track item.id) {
            <li><button type="button" class="w-full px-3 py-2 text-left text-[13px] font-semibold hover:bg-cr-tint focus-visible:bg-cr-tint"
              [disabled]="disabled()" (click)="choose(item.id); search.focus()">{{ item.label }}</button></li>
          }
        </ul>
      } @else {
        <p role="status" class="mt-2 text-[13px] text-cr-ink-muted">No matches found.</p>
      }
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
    this.query.set('');
    this.picked.emit(id);
  }
}
