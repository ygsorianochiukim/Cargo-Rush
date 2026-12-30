import { Meaning } from './meaning';
import { ChangeDetectionStrategy, Component, input } from '@angular/core';

import { Icon } from './icon';

@Component({
  selector: 'app-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Meaning, Icon],
  host: { class: 'block' },
  template: `
    <section
      class="portal-surface flex h-full min-h-0 flex-col">
      @if (heading()) {
        <header class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-cr-line px-4 py-3">
          @if (icon()) {
            <app-icon [name]="icon()!" [size]="18" class="text-cr-blue" />
          }
          <h2 class="text-[16px] font-semibold">{{ heading() }}</h2>
          @if (help()) {
            <app-meaning [topic]="heading()!" [message]="help()" />
          }
          @if (hint()) {
            <span class="ml-auto text-[12px] text-cr-ink-muted">{{ hint() }}</span>
          }
          <ng-content select="[card-actions]" />
        </header>
      }
      <div class="min-h-0 flex-1" [class.p-4]="padded()">
        <ng-content />
      </div>
    </section>
  `,
})
export class Card {
  readonly heading = input<string>();
  readonly icon = input<string>();
  readonly help = input('');
  readonly hint = input<string>();
  readonly padded = input(true);
}
