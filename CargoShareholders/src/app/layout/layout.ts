import { ThemeService } from '../services/shared/theme.service';
import { DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  effect,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterOutlet } from '@angular/router';
import { EMPTY, filter, fromEvent, map, startWith } from 'rxjs';

import { IdentityService } from '../services/identity/identity.service';
import { Icon } from '../shared/icon';
import { Sidebar } from './sidebar';

@Component({
  selector: 'app-layout',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, RouterOutlet, Sidebar],
  host: { class: 'block h-full' },
  templateUrl: './layout.html',
})
export class Layout {
  protected readonly theme = inject(ThemeService);
  protected readonly identity = inject(IdentityService);
  protected readonly drawerOpen = signal(false);
  private readonly router = inject(Router);
  private readonly window = inject(DOCUMENT).defaultView;
  private readonly drawer = viewChild<ElementRef<HTMLDialogElement>>('drawer');
  private readonly canvas = viewChild<ElementRef<HTMLDivElement>>('canvas');
  private readonly sidebarPreference = signal<boolean | null>(null);
  private readonly width = toSignal(
    this.window
      ? fromEvent(this.window, 'resize').pipe(map(() => this.window?.innerWidth ?? 1440))
      : EMPTY,
    { initialValue: this.window?.innerWidth ?? 1440 },
  );

  protected readonly title = toSignal(
    this.router.events.pipe(
      filter((event) => event instanceof NavigationEnd),
      startWith(null),
      map(() => {
        let route = this.router.routerState.snapshot.root;
        while (route.firstChild) route = route.firstChild;
        return (route.data['title'] as string | undefined) ?? 'Shareholder overview';
      }),
    ),
    { requireSync: true },
  );
  protected readonly overlay = computed(() => this.width() < 1024);
  protected readonly collapsed = computed(() => this.sidebarPreference() ?? true);
  protected readonly navigationExpanded = computed(() =>
    this.overlay() ? this.drawerOpen() : !this.collapsed(),
  );
  protected readonly navigationLabel = computed(() =>
    this.overlay()
      ? this.drawerOpen()
        ? 'Close navigation'
        : 'Open navigation'
      : this.collapsed()
        ? 'Expand sidebar'
        : 'Collapse sidebar',
  );

  constructor() {
    effect(() => {
      if (!this.overlay()) this.drawerOpen.set(false);
    });
    effect(() => {
      this.title();
      this.canvas()?.nativeElement.scrollTo({ top: 0, behavior: 'instant' });
    });
  }

  protected toggleNavigation(): void {
    if (!this.overlay()) {
      this.sidebarPreference.set(!this.collapsed());
      return;
    }
    const dialog = this.drawer()?.nativeElement;
    if (!dialog) return;
    if (dialog.open) {
      this.closeDrawer();
    } else {
      dialog.showModal();
      this.drawerOpen.set(true);
    }
  }

  protected closeDrawer(): void {
    this.drawer()?.nativeElement.close();
    this.drawerOpen.set(false);
  }
}
