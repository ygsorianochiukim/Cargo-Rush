import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';

import { Icon } from './icon';

@Component({
  selector: 'app-list-toolbar',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  template: `
    <div class="mb-4 flex items-center justify-between gap-3">
      <p class="text-[13px] text-cr-ink-muted">
        @if (count() !== null) {
          <span class="cr-num font-semibold text-cr-ink">{{ count() }}</span>
          {{ count() === 1 ? singular() : plural() }}
        }
      </p>

      <div class="flex flex-wrap justify-end gap-2">
        <ng-content select="[list-action]" />
        @if (showAdd()) {
          <button
            type="button"
            class="flex h-10 flex-none items-center gap-1.5 rounded-control bg-cr-blue px-4
                   text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover"
            (click)="add.emit()">
            <app-icon name="plus" [size]="16" />
            {{ actionLabel() }}
          </button>
        }
      </div>
    </div>
  `,
})
export class ListToolbar {
  readonly count = input<number | null>(null);
  readonly singular = input.required<string>();
  readonly plural = input.required<string>();
  readonly actionLabel = input.required<string>();
  readonly showAdd = input(true);

  readonly add = output<void>();
}
