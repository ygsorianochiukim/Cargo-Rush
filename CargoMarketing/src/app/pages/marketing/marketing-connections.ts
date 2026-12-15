import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Observable, finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';

interface ConnectionSettings {
  provider: string;
  model: string | null;
  providers: { value: string; label: string; default_model: string }[];
  has_key: boolean;
  key_needs_replacement: boolean;
  has_discord_token: boolean;
  token: { issued: boolean };
  discord_status: { state: string; tag?: string | null } | null;
  pairings: { id: string; code: string }[];
}

@Component({
  selector: 'app-marketing-connections',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Field, FormsModule],
  templateUrl: './marketing-connections.html',
})
export class MarketingConnections {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly settings = signal<ConnectionSettings | null>(null);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly provider = signal('');
  protected readonly model = signal('');
  protected readonly apiKey = signal('');
  protected readonly discordToken = signal('');
  protected readonly inputClass =
    'w-full rounded-control border border-cr-line bg-cr-surface px-3 py-2 text-sm';

  constructor() {
    this.load();
  }

  protected load(): void {
    this.request(this.api.get<ConnectionSettings>('assistant/settings'));
  }

  protected save(): void {
    const settings = this.settings();
    if (!settings || this.busy()) return;
    const model = this.model().trim() || null;
    const key = this.apiKey().trim();
    const token = this.discordToken().trim();
    if (this.provider() !== settings.provider && !key) {
      this.error.set('Enter an API key for the new AI provider.');
      return;
    }
    const changes = {
      ...(this.provider() !== settings.provider ? { llm_provider: this.provider() } : {}),
      ...(model !== settings.model ? { llm_model: model } : {}),
      ...(key ? { api_key: key } : {}),
      ...(token ? { discord_token: token } : {}),
    };
    if (Object.keys(changes).length) {
      this.request(
        this.api.put<ConnectionSettings>('assistant/settings', changes),
        'Connection settings saved.',
      );
    }
  }

  protected approvePairing(id: string): void {
    this.request(
      this.api.post<ConnectionSettings>(`assistant/pairings/${id}/approve`, {}),
      'Bot pairing approved.',
    );
  }

  private request(source: Observable<ConnectionSettings>, notice = ''): void {
    this.busy.set(true);
    this.error.set('');
    this.notice.set('');
    source
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.busy.set(false)),
      )
      .subscribe({
        next: (settings) => {
          this.settings.set(settings);
          this.provider.set(settings.provider);
          this.model.set(settings.model ?? '');
          this.apiKey.set('');
          this.discordToken.set('');
          this.notice.set(notice);
        },
        error: (response) => {
          const fields = response.error?.errors as Record<string, string[]> | undefined;
          this.error.set(
            Object.values(fields ?? {})[0]?.[0] ??
              response.error?.message ??
              'Could not load or save connection settings.',
          );
        },
      });
  }
}
