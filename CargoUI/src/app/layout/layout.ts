import { DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed, toObservable, toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterLink, RouterOutlet } from '@angular/router';
import {
  EMPTY,
  catchError,
  concatMap,
  distinctUntilChanged,
  exhaustMap,
  filter,
  fromEvent,
  interval,
  map,
  merge,
  of,
  startWith,
  switchMap,
  timeout,
  timer,
} from 'rxjs';

import { IdentityService } from '../services/identity/identity.service';
import { NotificationService } from '../services/notification/notification.service';
import { ApiService } from '../services/shared/api.service';
import { ThemeService } from '../services/shared/theme.service';
import { ConfirmHost } from '../shared/confirm';
import { Icon } from '../shared/icon';
import { LedgerForm } from '../shared/ledger-form';
import { LedgerDialog } from '../shared/ledger-dialog';
import { PaymentForm } from '../shared/payment-dialog';
import { RecordForm } from '../shared/record-form';
import { TripDialog } from '../shared/trip-dialog';
import { TripForm } from '../shared/trip-form';
import { ReportIssue } from '../pages/developer-tickets/report-issue';
import { PageFinder } from './page-finder';
import { Sidebar } from './sidebar';

@Component({
  selector: 'app-layout',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    RouterOutlet,
    RouterLink,
    Sidebar,
    PageFinder,
    Icon,
    TripForm,
    LedgerForm,
    RecordForm,
    PaymentForm,
    ConfirmHost,
    ReportIssue,
  ],
  templateUrl: './layout.html',
})
export class Layout {
  protected readonly theme = inject(ThemeService);
  private readonly router = inject(Router);
  private readonly identity = inject(IdentityService);
  private readonly notifications = inject(NotificationService);
  private readonly tripDialog = inject(TripDialog);
  protected readonly tripOpen = this.tripDialog.open;
  protected readonly ledgerOpen = inject(LedgerDialog).open;
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);

  private readonly width = signal(typeof window === 'undefined' ? 1440 : window.innerWidth);
  private readonly desktopCollapsed = signal<boolean | null>(null);
  private readonly drawer = viewChild.required<ElementRef<HTMLDialogElement>>('drawer');

  protected readonly drawerOpen = signal(false);
  protected readonly navigationFailed = signal(false);
  protected readonly canCreateTrip = computed(() => this.identity.can('trips.manage'));
  protected readonly canSeeNotifications = computed(() => this.identity.can('notifications.view'));

  protected readonly unread = signal(0);
  protected readonly reportOpen = signal(false);
  protected readonly reportPage = signal('/');

  protected reportIssue(): void {
    this.reportPage.set(this.router.url.split(/[?#;]/, 1)[0]);
    this.reportOpen.set(true);
  }

  protected readonly title = toSignal(
    this.router.events.pipe(
      filter((e) => e instanceof NavigationEnd),
      startWith(null),
      map(() => {
        let route = this.router.routerState.snapshot.root;
        while (route.firstChild) route = route.firstChild;

        return (route.data?.['title'] as string | undefined) ?? 'Dashboard';
      }),
    ),
    { initialValue: 'Dashboard' },
  );

  protected readonly collapsed = computed(
    () => this.desktopCollapsed() ?? this.width() < 1280,
  );
  protected readonly overlay = computed(() => this.width() < 1024);

  protected readonly navigationExpanded = computed(() => this.overlay() ? this.drawerOpen() : !this.collapsed());
  protected readonly navigationLabel = computed(() =>
    this.overlay()
      ? this.drawerOpen() ? 'Close navigation' : 'Open navigation'
      : this.collapsed() ? 'Expand sidebar' : 'Collapse sidebar',
  );

  constructor() {
    this.loadNavigation();

    toObservable(this.canSeeNotifications).pipe(
      switchMap((allowed) =>
        allowed
          ? timer(0, 60_000).pipe(
              exhaustMap(() => this.notifications.list({ per_page: 1 }).pipe(catchError(() => EMPTY))),
            )
          : of(null),
      ),
      takeUntilDestroyed(),
    ).subscribe((res) => this.unread.set(Number(res?.meta?.['unread'] ?? 0)));

    if (typeof window !== 'undefined') {
      if (new URLSearchParams(window.location.search).get('new') === 'trip') {
        this.newTrip();
      }

      this.reportOfficePresence(window);

      fromEvent(window, 'resize').pipe(takeUntilDestroyed()).subscribe(() => {
        this.width.set(window.innerWidth);
        if (!this.overlay() && this.drawerOpen()) this.closeDrawer();
      });
    }
  }

  protected loadNavigation(): void {
    this.navigationFailed.set(false);
    this.identity.loadNavigation().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      error: () => this.navigationFailed.set(true),
    });
  }

  private reportOfficePresence(window: Window): void {
    const tab = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte) =>
      byte.toString(16).padStart(2, '0'),
    ).join('');
    const tabStatus = toSignal(
      merge(
        fromEvent(this.document, 'visibilitychange'),
        fromEvent(window, 'focus'),
        fromEvent(window, 'blur'),
        fromEvent(window, 'pageshow'),
      ).pipe(
        startWith(null),
        map(() => (!this.document.hidden && this.document.hasFocus() ? 'active' : 'background')),
        distinctUntilChanged(),
      ),
      { requireSync: true },
    );
    const activity = computed(() => ({
      tab,
      page: this.title(),
      task: this.tripDialog.open()
        ? this.tripDialog.trip()
          ? 'Editing a trip'
          : 'Adding a trip'
        : null,
      tab_status: tabStatus(),
    }));

    merge(toObservable(activity), interval(25_000))
      .pipe(
        concatMap(() =>
          this.api.postVoid('me/office-presence', activity()).pipe(
            timeout(10_000),
            catchError(() => EMPTY),
          ),
        ),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe();
  }

  protected newTrip(): void {
    if (this.canCreateTrip()) this.tripDialog.create();
  }

  protected toggleNavigation(): void {
    if (this.overlay()) {
      this.drawer().nativeElement.showModal();
      this.drawerOpen.set(true);
      return;
    }

    this.desktopCollapsed.set(!this.collapsed());
  }

  protected closeDrawer(): void {
    this.drawer().nativeElement.close();
    this.drawerOpen.set(false);
  }

  protected onDrawerClosed(): void {
    this.drawerOpen.set(this.drawer().nativeElement.open);
  }

  protected onDrawerClick(event: MouseEvent): void {
    if (event.target === this.drawer().nativeElement) this.closeDrawer();
  }

  protected onDrawerEscape(event: Event): void {
    // Let an open account menu or dialog handle Escape before the drawer closes.
    if (this.drawer().nativeElement.querySelector('[role="menu"], [aria-modal="true"]')) {
      event.preventDefault();
    }
  }
}
