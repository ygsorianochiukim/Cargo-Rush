import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { ApiService } from '../services/shared/api.service';
import { Modal } from '../shared/modal';

interface DiscordAccount {
  id: string;
  discord_id: string;
  label: string | null;
}

interface DiscordPreview {
  discord_id: string;
  tag: string;
}

@Component({
  selector: 'app-discord-office-link',
  imports: [FormsModule, Modal],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-modal [(open)]="open" title="Link Discord" icon="shield" [locked]="busy()">
      @if (open()) {
        <div class="grid gap-3 text-sm">
          @if (accounts().length) {
            <ul class="divide-y divide-cr-line">
              @for (account of accounts(); track account.id) {
                <li class="flex items-center justify-between gap-3 py-2">
                  <span>{{ account.label || 'Linked Discord account' }} · {{ account.discord_id }}</span>
                  <button type="button" class="font-semibold text-cr-red" [disabled]="busy()" (click)="unlink(account.id)">
                    Unlink
                  </button>
                </li>
              }
            </ul>
          }
          @if (preview(); as account) {
            <p>Confirm this is your Discord account before linking.</p>
            <p class="wrap-anywhere"><strong>{{ account.tag }}</strong> · {{ account.discord_id }}</p>
            <div class="flex flex-wrap gap-2">
              <button type="button" class="rounded-control bg-cr-blue px-3 py-2 font-semibold text-cr-surface disabled:opacity-50"
                [disabled]="busy()" (click)="submit(true)">Confirm link</button>
              <button type="button" class="rounded-control border border-cr-line px-3 py-2"
                [disabled]="busy()" (click)="preview.set(null)">Back</button>
            </div>
          } @else {
            <p>DM your approved Cargo Rush bot <code>link</code>, then paste the code it sends you.</p>
            <form class="grid gap-2" (ngSubmit)="submit(false)">
              <label class="grid gap-1 font-semibold">
                Discord link code
                <input name="code" autocomplete="off" maxlength="24" spellcheck="false"
                  class="rounded-control border border-cr-line bg-cr-surface px-3 py-2 font-mono font-normal"
                  [(ngModel)]="code" />
              </label>
              <button type="submit" class="justify-self-start rounded-control bg-cr-blue px-3 py-2 font-semibold text-cr-surface disabled:opacity-50"
                [disabled]="busy() || code().trim().length !== 24">Check code</button>
            </form>
          }
          @if (error()) {
            <p role="alert" class="text-cr-red">{{ error() }}</p>
          }
          @if (notice()) {
            <p role="status" class="text-cr-success">{{ notice() }}</p>
          }
        </div>
      }
    </app-modal>
  `,
})
export class DiscordOfficeLink {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly path = 'me/discord-office-link';

  protected readonly open = signal(false);
  protected readonly busy = signal(false);
  protected readonly code = signal('');
  protected readonly accounts = signal<DiscordAccount[]>([]);
  protected readonly preview = signal<DiscordPreview | null>(null);
  protected readonly error = signal('');
  protected readonly notice = signal('');

  show(): void {
    this.code.set('');
    this.preview.set(null);
    this.error.set('');
    this.notice.set('');
    this.accounts.set([]);
    this.open.set(true);
    this.refresh();
  }

  protected submit(confirm: boolean): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    this.api.post<DiscordPreview>(this.path, { code: this.code().trim().toLowerCase(), confirm })
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false)))
      .subscribe({
        next: (account) => {
          if (confirm) {
            this.code.set('');
            this.preview.set(null);
            this.notice.set('Discord linked. You can now ask a Virtual Office agent in Discord.');
            this.refresh();
          } else {
            this.preview.set(account);
          }
        },
        error: (error: HttpErrorResponse) => this.error.set(error.error?.message ?? 'Could not link Discord. Try again.'),
      });
  }

  protected unlink(id: string): void {
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    this.api.delete(`${this.path}/${id}`)
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false)))
      .subscribe({
        next: () => {
          this.accounts.update((accounts) => accounts.filter((account) => account.id !== id));
          this.notice.set('Discord account unlinked.');
        },
        error: () => this.error.set('Could not unlink Discord. Try again.'),
      });
  }

  private refresh(): void {
    this.api.get<DiscordAccount[]>(this.path)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (accounts) => this.accounts.set(accounts),
        error: () => this.error.set('Could not load linked Discord accounts.'),
      });
  }
}
