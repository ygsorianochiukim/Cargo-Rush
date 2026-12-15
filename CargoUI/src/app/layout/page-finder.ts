import { ChangeDetectionStrategy, Component, computed, inject, input, output, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';

import { NavItem } from '../models/identity/identity.model';
import { IdentityService } from '../services/identity/identity.service';
import { Icon } from '../shared/icon';
import { Modal } from '../shared/modal';

@Component({
  selector: 'app-page-finder',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, Modal, RouterLink],
  templateUrl: './page-finder.html',
})
export class PageFinder {
  private readonly router = inject(Router);

  readonly loadFailed = input(false);
  readonly retry = output<void>();

  protected readonly pages = inject(IdentityService).navigation;
  protected readonly open = signal(false);
  protected readonly query = signal('');
  protected readonly matches = computed(() => {
    const pages = this.pages() ?? [];
    const query = this.query().trim().toLowerCase();
    if (!query) return pages;

    const words = query.split(/\s+/);
    const includesWords = (text: string) => words.every((word) => text.includes(word));
    const pageMatches: NavItem[] = [];
    const sectionMatches: NavItem[] = [];

    for (const page of pages) {
      const name = `${page.label} ${page.route}`.toLowerCase();
      if (includesWords(name)) {
        pageMatches.push(page);
      } else if (includesWords(`${name} ${page.group.toLowerCase()}`)) {
        sectionMatches.push(page);
      }
    }

    return [...pageMatches, ...sectionMatches];
  });

  protected show(): void {
    this.query.set('');
    this.open.set(true);
  }

  protected openFirst(event: SubmitEvent): void {
    event.preventDefault();
    const first = this.matches()[0];
    if (!this.query().trim() || !first) return;

    this.open.set(false);
    void this.router.navigateByUrl(first.route);
  }
}
