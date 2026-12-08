import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize, switchMap } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

type Portal = 'shareholders' | 'marketing';
type PortalOverrides = Record<Portal, boolean | null>;

interface Account {
  id: number;
  name: string;
  email: string;
  role: string;
  access: Record<Portal, boolean>;
  overrides: PortalOverrides;
}

@Component({
  selector: 'app-portal-access',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, Card],
  templateUrl: './portal-access.page.html',
})
export class PortalAccessPage {
  private readonly api = inject(ApiService);
  private readonly identity = inject(IdentityService);

  protected readonly accounts = signal<Account[] | null>(null);
  protected readonly search = signal('');
  protected readonly selected = signal<Account | null>(null);
  protected readonly overrides = signal<PortalOverrides>({ shareholders: null, marketing: null });
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly portals: readonly { key: Portal; label: string }[] = [
    { key: 'shareholders', label: 'Shareholders' },
    { key: 'marketing', label: 'Marketing' },
  ];
  protected readonly results = computed(() => {
    const query = this.search().trim().toLowerCase();
    return (this.accounts() ?? []).filter(({ name, email }) =>
      `${name} ${email}`.toLowerCase().includes(query),
    );
  });
  protected readonly dirty = computed(() => {
    const saved = this.selected()?.overrides;
    const changed = this.overrides();
    return !!saved && this.portals.some(({ key }) => saved[key] !== changed[key]);
  });

  constructor() {
    this.load();
  }

  protected load(): void {
    this.busy.set(true);
    this.error.set('');
    this.api.get<Account[]>('access/portals').pipe(finalize(() => this.busy.set(false))).subscribe({
      next: accounts => this.accounts.set(accounts),
      error: () => this.error.set('Could not load employee accounts.'),
    });
  }

  protected select(account: Account): void {
    this.selected.set(account);
    this.overrides.set(account.overrides);
    this.notice.set('');
    this.error.set('');
  }

  protected setAccess(portal: Portal, value: boolean | null): void {
    this.overrides.update(current => ({ ...current, [portal]: value }));
    this.notice.set('');
  }

  protected save(): void {
    const account = this.selected();
    if (!account || this.busy() || !this.dirty()) return;

    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    this.api.put<Account>(`access/portals/${account.id}`, this.overrides())
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: updated => {
          this.accounts.update(accounts => accounts?.map(item => item.id === updated.id ? updated : item) ?? null);
          this.select(updated);
          this.notice.set('Portal access saved.');
          if (updated.id === this.identity.me()?.id) {
            this.identity.load().pipe(switchMap(() => this.identity.loadNavigation())).subscribe({
              error: () => this.notice.set('Portal access saved. Refresh to update your menu.'),
            });
          }
        },
        error: () => this.error.set('Could not save portal access. Try again.'),
      });
  }
}
