import { ChangeDetectionStrategy, Component, ElementRef, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize, switchMap } from 'rxjs';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';

const DOCUMENT_COMPANIES = [
  { key: 'cargo_rush', label: 'Cargo Rush' },
  { key: 'eisenlink', label: 'Eisenlink' },
] as const;
type DocumentCompany = typeof DOCUMENT_COMPANIES[number]['key'];
type AccessTab = 'general' | 'documents';
type GeneralPortal = 'shareholders' | 'marketing' | 'coop';
type Portal = GeneralPortal | 'shareholder_document_upload';
type AccessSetting = Portal | 'cash_flow_account_link';
type PortalOverrides = Record<Portal, boolean | null>;

interface Account {
  id: number;
  name: string;
  email: string;
  role: string;
  access: Record<AccessSetting, boolean> & { shareholder_document_companies?: DocumentCompany[] };
  overrides: Record<AccessSetting, boolean | null> & { shareholder_document_companies?: DocumentCompany[] | null };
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
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  protected readonly accounts = signal<Account[] | null>(null);
  protected readonly search = signal('');
  protected readonly selected = signal<Account | null>(null);
  protected readonly overrides = signal<PortalOverrides>({
    shareholders: null,
    marketing: null,
    coop: null,
    shareholder_document_upload: null,
  });
  protected readonly busy = signal(false);
  protected readonly accessTab = signal<AccessTab>('general');
  protected readonly documentCompanies = DOCUMENT_COMPANIES;
  protected readonly documentSelection = signal<readonly DocumentCompany[]>([]);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly portals: readonly { key: GeneralPortal; label: string }[] = [
    { key: 'shareholders', label: 'Shareholders' },
    { key: 'marketing', label: 'Marketing' },
    { key: 'coop', label: 'Coop (eMart)' },
  ];
  protected readonly results = computed(() => {
    const query = this.search().trim().toLowerCase();
    return (this.accounts() ?? []).filter(({ name, email }) =>
      `${name} ${email}`.toLowerCase().includes(query),
    );
  });
  private readonly documentSelectionChanged = computed(() => {
    const account = this.selected();
    if (!account) return false;
    const saved = this.savedCompanies(account);
    return this.documentCompanies.some(({ key }) => saved.includes(key) !== this.documentSelection().includes(key));
  });
  protected readonly dirty = computed(() => {
    const saved = this.selected()?.overrides;
    const changed = this.overrides();
    return !!saved && (
      this.portals.some(({ key }) => (saved[key] ?? null) !== changed[key]) ||
      (saved.shareholder_document_upload ?? null) !== changed.shareholder_document_upload ||
      this.documentSelectionChanged()
    );
  });

  constructor() {
    this.load();
  }

  protected load(): void {
    this.busy.set(true);
    this.error.set('');
    this.api.get<Account[]>('access/portals').pipe(finalize(() => this.busy.set(false))).subscribe({
      next: accounts => {
        const selected = accounts.find(account => account.id === this.selected()?.id);
        this.accounts.set(accounts);
        if (selected) this.select(selected);
        else this.selected.set(null);
      },
      error: () => this.error.set('Could not load employee accounts.'),
    });
  }

  protected select(account: Account): void {
    this.selected.set(account);
    const { shareholders, marketing, coop = null, shareholder_document_upload = null } = account.overrides;
    this.overrides.set({ shareholders, marketing, coop, shareholder_document_upload });
    this.documentSelection.set(this.savedCompanies(account));
    this.notice.set('');
    this.error.set('');
  }

  protected setAccess(portal: Portal, value: boolean | null): void {
    this.overrides.update(current => ({ ...current, [portal]: value }));
    this.notice.set('');
  }

  protected selectAccessTab(tab: AccessTab, focus = false): void {
    this.accessTab.set(tab);
    if (focus) this.host.nativeElement.querySelector<HTMLButtonElement>(`#portal-access-tab-${tab}`)?.focus();
  }

  protected setDocumentCompany(company: DocumentCompany, visible: boolean): void {
    this.documentSelection.update(current => this.documentCompanies
      .map(({ key }) => key)
      .filter(key => key === company ? visible : current.includes(key)));
    this.notice.set('');
  }

  protected setCashFlowEdit(enabled: boolean): void {
    const account = this.selected();
    if (!account || this.busy() || (enabled && !account.access.shareholders)) return;

    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    this.api.patch<Account>(`access/portals/${account.id}`, { cash_flow_account_link: enabled })
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: updated => {
          this.updateAccount(updated);
          const draft = this.overrides();
          this.overrides.set({
            shareholders: draft.shareholders === account.overrides.shareholders ? updated.overrides.shareholders : draft.shareholders,
            marketing: draft.marketing === account.overrides.marketing ? updated.overrides.marketing : draft.marketing,
            coop: draft.coop === (account.overrides.coop ?? null) ? updated.overrides.coop ?? null : draft.coop,
            shareholder_document_upload: draft.shareholder_document_upload === (account.overrides.shareholder_document_upload ?? null)
              ? updated.overrides.shareholder_document_upload ?? null
              : draft.shareholder_document_upload,
          });
          if (!this.documentSelectionChanged()) this.documentSelection.set(this.savedCompanies(updated));
          this.selected.set(updated);
          this.notice.set(enabled ? 'Cash Flow editing enabled for one save.' : 'Cash Flow editing locked.');
        },
        error: () => this.error.set('Could not update Cash Flow editing access. Refresh and try again.'),
      });
  }

  protected save(): void {
    const account = this.selected();
    if (!account || this.busy() || !this.dirty()) return;

    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    const { shareholders, marketing, coop, shareholder_document_upload } = this.overrides();
    const documentAccessChanged = shareholder_document_upload !== (account.overrides.shareholder_document_upload ?? null);
    this.api.put<Account>(`access/portals/${account.id}`, {
      shareholders,
      marketing,
      ...(coop !== (account.overrides.coop ?? null) ? { coop } : {}),
      ...(documentAccessChanged ? { shareholder_document_upload } : {}),
      ...(this.documentSelectionChanged() ? { shareholder_document_companies: this.documentSelection() } : {}),
    })
      .pipe(finalize(() => this.busy.set(false)))
      .subscribe({
        next: updated => {
          this.updateAccount(updated);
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

  private updateAccount(updated: Account): void {
    this.accounts.update(accounts => accounts?.map(item => item.id === updated.id ? updated : item) ?? null);
  }

  private savedCompanies(account: Account): readonly DocumentCompany[] {
    return account.overrides.shareholder_document_companies ?? this.documentCompanies.map(({ key }) => key);
  }
}
