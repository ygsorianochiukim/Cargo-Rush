import { ChangeDetectionStrategy, Component, effect, inject, input, signal } from '@angular/core';

import { TruckOwner } from '../models/trucker/trucker.model';
import { RecordDialog } from './record-dialog';
import { RecordSpec } from './record-form-spec';

@Component({
  selector: 'app-owner-login-notice',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (credentials(); as login) {
      <div class="mb-4 flex flex-wrap items-start justify-between gap-3 rounded-card border border-cr-success/40 bg-cr-surface p-4" role="status">
        <div>
          <p class="text-[14px] font-semibold">Owners app login created for {{ login.name }}</p>
          <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-[13px]">
            <dt class="text-cr-ink-muted">Username</dt>
            <dd class="font-semibold">{{ login.username }}</dd>
            <dt class="text-cr-ink-muted">Temporary password</dt>
            <dd class="font-semibold">{{ login.password }}</dd>
          </dl>
          <p class="mt-2 text-[13px] text-cr-ink-muted">The owner will change this password the first time they sign in.</p>
        </div>
        <button type="button" class="h-8 rounded-control px-2 text-[13px] font-semibold text-cr-blue hover:bg-cr-tint"
          (click)="credentials.set(null)">Dismiss</button>
      </div>
    }
  `,
})
export class OwnerLoginNotice {
  private readonly dialog = inject(RecordDialog);
  readonly spec = input.required<RecordSpec<TruckOwner>>();
  protected readonly credentials = signal<{ name: string; username: string; password: string } | null>(null);

  constructor() {
    effect((onCleanup) => {
      const subscription = this.dialog.savedFor(this.spec()).subscribe((owner) => {
        if (owner.login_username && owner.default_password) {
          this.credentials.set({ name: owner.name, username: owner.login_username, password: owner.default_password });
        }
      });
      onCleanup(() => subscription.unsubscribe());
    });
  }
}
