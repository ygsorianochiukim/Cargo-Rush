import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';

import { Icon } from '../../shared/icon';

export interface SettingsCategoryLink {
  id: string;
  label: string;
  icon: string;
}

@Component({
  selector: 'app-settings-category-nav',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, RouterLink],
  template: `
    <label class="grid gap-1.5 text-sm font-semibold md:hidden">
      Settings category
      <select class="h-11 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-sm font-medium"
        (change)="selectCategory($any($event.target).value)">
        @for (category of categories(); track category.id) {
          <option [value]="category.id" [selected]="selected() === category.id">{{ category.label }}</option>
        }
      </select>
    </label>

    <nav aria-label="Settings categories" class="hidden rounded-card bg-cr-surface p-2 ring-1 ring-cr-line/60 md:gap-1"
      [class]="horizontal() ? 'md:flex md:flex-wrap' : 'md:grid'">
      @for (category of categories(); track category.id) {
        <a [routerLink]="[]" [queryParams]="{ category: category.id }" queryParamsHandling="merge"
          [attr.aria-current]="selected() === category.id ? 'page' : null"
          class="flex min-h-10 items-center gap-2.5 rounded-control px-3 py-2 text-sm font-semibold text-cr-ink-muted hover:bg-cr-tint hover:text-cr-ink aria-[current=page]:bg-cr-tint aria-[current=page]:text-cr-blue">
          <app-icon [name]="category.icon" [size]="17" />
          <span>{{ category.label }}</span>
        </a>
      }
    </nav>
  `,
})
export class SettingsCategoryNav {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);

  readonly categories = input.required<readonly SettingsCategoryLink[]>();
  readonly selected = input.required<string>();
  readonly horizontal = input(false);

  protected selectCategory(id: string): void {
    void this.router.navigate([], { relativeTo: this.route, queryParams: { category: id }, queryParamsHandling: 'merge' });
  }
}
