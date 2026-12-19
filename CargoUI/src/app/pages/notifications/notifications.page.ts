import { ChangeDetectionStrategy, Component, computed, inject, linkedSignal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { Router, RouterLink } from '@angular/router';
import { map } from 'rxjs';

import { NotificationItem } from '../../models/notification/notification.model';
import { NotificationService } from '../../services/notification/notification.service';
import { TONE_CLASS } from '../../shared/status';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';
import { EmptyState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-notifications',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Icon, RouterLink, SkeletonRows, EmptyState],
  template: `
    <app-card
      heading="Notifications"
      icon="bell"
      [hint]="unread() + ' unread'"
      [padded]="false">
      @if (items(); as list) {
        @if (list.length === 0) {
          <app-empty-state
            icon="bell"
            title="You are all caught up"
            body="Billing reminders, incident updates, and system notifications will appear here." />
        } @else {
          <ul class="flex flex-col">
            @for (n of list; track n.id) {
              <li
                class="flex gap-3 border-b border-cr-line/70 px-4 py-3.5 last:border-0"
                [class.bg-cr-tint]="!n.read">
                <span
                  class="flex h-9 w-9 flex-none items-center justify-center rounded-full"
                  [class]="toneClass[n.tone]">
                  <app-icon [name]="n.icon" [size]="18" />
                </span>
                <span class="min-w-0 flex-1">
                  <span class="flex items-center gap-2">
                    <span class="truncate text-[14px] font-semibold">{{ n.title }}</span>
                    @if (!n.read) {
                      <span class="cr-meta flex-none rounded-full bg-cr-blue px-1.5 text-cr-surface">
                        New
                      </span>
                    }
                  </span>
                  <span class="mt-0.5 block text-[13px] text-cr-ink-muted">{{ n.detail }}</span>
                  @if (n.action_url; as action) {
                    <a class="mt-1 inline-block text-sm font-semibold text-cr-blue hover:underline"
                      [routerLink]="router.parseUrl(action)" (click)="markRead(n)">Open billing cutoff</a>
                  }
                </span>
                <span class="flex-none text-[11px] whitespace-nowrap text-cr-ink-muted">
                  {{ n.at }}
                </span>
              </li>
            }
          </ul>
        }
      } @else {
        <app-skeleton-rows [count]="5" />
      }
    </app-card>
  `,
})
export class NotificationsPage {
  private readonly notificationsApi = inject(NotificationService);

  protected readonly router = inject(Router);
  private readonly loadedItems = toSignal(this.notificationsApi.list().pipe(map((r) => r.data)), {
    initialValue: null,
  });

  protected readonly items = linkedSignal(() => this.loadedItems());
  protected readonly unread = computed(() => (this.items() ?? []).filter((n) => !n.read).length);

  protected readonly toneClass = TONE_CLASS;

  protected markRead(notification: NotificationItem): void {
    if (notification.read) return;

    this.notificationsApi.markRead(notification.id).subscribe({
      next: (updated) => this.items.update((items) => items?.map((item) => item.id === updated.id ? updated : item) ?? null),
      error: () => {},
    });
  }
}
