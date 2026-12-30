import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  ElementRef,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { IsActiveMatchOptions, Router, RouterLink, RouterLinkActive } from '@angular/router';
import { finalize } from 'rxjs';

import { IdentityService } from '../services/identity/identity.service';
import { Icon } from '../shared/icon';
import { Wordmark } from '../shared/wordmark';

@Component({
  selector: 'app-sidebar',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, RouterLink, RouterLinkActive, Wordmark],
  host: { class: 'block h-full' },
  templateUrl: './sidebar.html',
})
export class Sidebar {
  private readonly identity = inject(IdentityService);
  private readonly router = inject(Router);
  private readonly accountButton = viewChild<ElementRef<HTMLButtonElement>>('accountButton');
  private readonly signOutButton = viewChild<ElementRef<HTMLButtonElement>>('signOutButton');
  readonly collapsed = input(false);
  readonly navigate = output<void>();
  protected readonly me = this.identity.me;
  protected readonly canViewShareholders = computed(() => this.identity.canViewShareholders());
  protected readonly accountOpen = signal(false);
  protected readonly signingOut = signal(false);
  protected readonly signOutFailed = signal(false);
  protected readonly initials = computed(
    () =>
      this.me()
        ?.name?.trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('') || 'CR',
  );

  protected readonly navigation = [
    { path: '/shareholder', label: 'Dashboard', icon: 'dashboard' },
    { path: '/shareholder/shares', label: 'Shares', icon: 'clipboard' },
    { path: '/shareholder/financial-activity', label: 'Financial Activity', icon: 'billing' },
    { path: '/shareholder/financial-statistics', label: 'Financial Statistics', icon: 'chart' },
    { path: '/shareholder/quarterly-summary', label: 'Quarterly Summary', icon: 'calendar' },
    { path: '/shareholder/cash-flow', label: 'Cash Flow', icon: 'trend' },
    { path: '/shareholder/assets', label: 'Assets', icon: 'shipments' },
    { path: '/shareholder/documents', label: 'Documents', icon: 'clipboard' },
    { path: '/shareholder/resolutions', label: 'Resolutions', icon: 'clipboard' },
  ];
  protected readonly activeOptions: IsActiveMatchOptions = {
    paths: 'exact',
    queryParams: 'ignored',
    matrixParams: 'ignored',
    fragment: 'ignored',
  };

  constructor() {
    effect(() => {
      if (this.accountOpen()) this.signOutButton()?.nativeElement.focus();
    });
  }

  protected dismissAccount(event: Event): void {
    if (!this.accountOpen()) return;
    event.preventDefault();
    event.stopPropagation();
    this.accountOpen.set(false);
    this.accountButton()?.nativeElement.focus();
  }

  protected signOut(): void {
    this.signingOut.set(true);
    this.signOutFailed.set(false);
    this.identity
      .logout()
      .pipe(finalize(() => this.signingOut.set(false)))
      .subscribe({
        next: () => void this.router.navigateByUrl('/login'),
        error: () => {
          this.signOutFailed.set(true);
          this.identity.load().subscribe({ error: () => void this.router.navigateByUrl('/login') });
        },
      });
  }
}
