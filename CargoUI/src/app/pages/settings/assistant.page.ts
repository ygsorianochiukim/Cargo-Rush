import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable } from 'rxjs';

import {
  AssistantBotRole,
  AssistantDiscordUser,
  AssistantProvider,
  AssistantSettings,
  AssistantSettingsPayload,
} from '../../models/assistant/assistant.model';
import { AssistantService } from '../../services/assistant/assistant.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';

const INPUT =
  'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none disabled:opacity-60';
const PRIMARY =
  'h-10 rounded-control bg-cr-blue px-4 text-[14px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60';
const SECONDARY =
  'h-10 rounded-control border border-cr-line px-4 text-[14px] font-semibold text-cr-ink-muted transition-colors hover:bg-cr-tint disabled:opacity-60';

@Component({
  selector: 'app-assistant-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Field, RouterLink],
  templateUrl: './assistant.page.html',
})
export class AssistantPage {
  private readonly api = inject(AssistantService);

  private readonly params = toSignal(inject(ActivatedRoute).queryParamMap, { requireSync: true });

  protected readonly categories = [
    { id: 'assistant-and-ai', label: 'Assistant & AI', icon: 'gauge' },
    { id: 'discord-connection', label: 'Discord connection', icon: 'route' },
    { id: 'access-and-permissions', label: 'Access & permissions', icon: 'shield' },
  ];
  protected readonly selected = computed(() => {
    const id = this.params().get('section');
    return this.categories.find((category) => category.id === id) ?? this.categories[0];
  });

  protected readonly input = INPUT;
  protected readonly primary = PRIMARY;
  protected readonly secondary = SECONDARY;

  protected readonly settings = signal<AssistantSettings | null>(null);
  protected readonly busy = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly errors = signal<Record<string, string[]>>({});

  protected readonly enabled = signal(false);
  protected readonly provider = signal<AssistantProvider>('deepseek');
  protected readonly model = signal('');
  protected readonly apiKey = signal('');
  protected readonly thinking = signal(false);
  protected readonly role = signal<AssistantBotRole>('accountant');

  protected readonly newId = signal('');
  protected readonly newLabel = signal('');

  protected readonly discordToken = signal('');

  protected readonly defaultModel = computed(
    () => this.settings()?.providers.find((p) => p.value === this.provider())?.default_model ?? '',
  );

  protected readonly providerLabel = computed(
    () => this.settings()?.providers.find((p) => p.value === this.provider())?.label ?? 'AI',
  );

  protected readonly dirty = computed(() => {
    const s = this.settings();
    if (s === null) return false;

    return (
      this.apiKey().trim() !== '' ||
      this.discordToken().trim() !== '' ||
      this.enabled() !== s.enabled ||
      this.provider() !== s.provider ||
      this.model().trim() !== (s.model ?? '') ||
      this.thinking() !== s.thinking ||
      this.role() !== s.bot_role
    );
  });

  constructor() {
    this.reload();

    let ticks = 0;
    const timer = setInterval(() => {
      ticks++;
      const s = this.settings();
      if (s === null || this.busy()) return;
      if (!s.token.issued || ticks % 6 === 0) this.reload();
    }, 5_000);

    inject(DestroyRef).onDestroy(() => clearInterval(timer));
  }

  protected reload(): void {
    this.api.settings().subscribe({
      next: (s) => this.load(s, this.settings() === null),
      error: (e: unknown) => this.failure.set(this.messageFor(e, 'Could not load the assistant settings.')),
    });
  }

  protected pickProvider(value: AssistantProvider): void {
    if (value !== this.provider()) this.model.set('');
    this.provider.set(value);
  }

  protected errorFor(field: string): string | null {
    return this.errors()[field]?.[0] ?? null;
  }

  protected save(): void {
    const payload: AssistantSettingsPayload = {
      enabled: this.enabled(),
      llm_provider: this.provider(),
      llm_model: this.model().trim() || null,
      llm_thinking: this.provider() === 'deepseek' && this.thinking(),
      bot_role: this.role(),
      ...(this.apiKey().trim() !== '' ? { api_key: this.apiKey().trim() } : {}),
      ...(this.discordToken().trim() !== '' ? { discord_token: this.discordToken().trim() } : {}),
    };

    this.run(this.api.save(payload), 'Saved.', () => {
      this.apiKey.set('');
      this.discordToken.set('');
    });
  }

  protected removeKey(): void {
    if (!confirm('Remove the saved AI key? The assistant stops answering until a new one is saved.')) return;
    this.run(this.api.save({ clear_key: true }), 'Key removed.');
  }

  protected addUser(): void {
    this.run(this.api.addDiscordUser(this.newId().trim(), this.newLabel().trim()), 'Added.', () => {
      this.newId.set('');
      this.newLabel.set('');
    });
  }

  protected removeUser(id: string): void {
    this.run(this.api.removeDiscordUser(id), 'Removed.');
  }

  protected setReceiptAccess(user: AssistantDiscordUser, enabled: boolean): void {
    this.run(this.api.addDiscordUser(user.discord_id, user.label, enabled), 'Receipt access saved.');
  }

  protected approve(id: string): void {
    this.run(this.api.approvePairing(id), 'Approved. The bot connects within a few seconds.');
  }

  protected dismiss(id: string): void {
    this.run(this.api.dismissPairing(id), 'Dismissed.');
  }

  protected revokeToken(): void {
    if (!confirm('Disconnect the bot? It stops answering and asks to connect again, which you approve here.')) return;
    this.run(this.api.revokeToken(), 'Disconnected.');
  }

  protected discordHint(error: string | null | undefined): string {
    const text = (error ?? '').toLowerCase();

    if (text.includes('disallowed intents')) {
      return 'Turn on Message Content Intent: Discord Developer Portal → your app → Bot → Privileged Gateway Intents, then save there. The bot retries within a minute.';
    }

    if (text.includes('invalid') || text.includes('token')) {
      return 'The token is wrong or was reset. In the Developer Portal → Bot → Reset Token, copy the new one and enter it under Discord bot token.';
    }

    return error ?? 'Check the token in the Developer Portal.';
  }

  protected when(iso: string | null): string {
    return iso === null ? '' : new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
  }

  private run(request: Observable<AssistantSettings>, success: string, after?: () => void): void {
    this.busy.set(true);
    this.clearMessages();

    request.subscribe({
      next: (s) => {
        this.busy.set(false);
        this.load(s, false);
        this.notice.set(success);
        after?.();
      },
      error: (e: unknown) => this.fail(e),
    });
  }

  private load(s: AssistantSettings, resetForm = true): void {
    this.settings.set(s);

    if (resetForm || !this.dirty()) {
      this.enabled.set(s.enabled);
      this.provider.set(s.provider);
      this.model.set(s.model ?? '');
      this.thinking.set(s.thinking);
      this.role.set(s.bot_role);
    }
  }

  private clearMessages(): void {
    this.failure.set(null);
    this.notice.set(null);
    this.errors.set({});
  }

  private fail(e: unknown): void {
    this.busy.set(false);
    const body = e instanceof HttpErrorResponse ? (e.error as { errors?: Record<string, string[]> } | null) : null;
    this.errors.set(body?.errors ?? {});
    this.failure.set(this.messageFor(e, 'That did not save. Try again.'));
  }

  private messageFor(e: unknown, fallback: string): string {
    if (e instanceof HttpErrorResponse) {
      const message = (e.error as { message?: string } | null)?.message;
      if (e.status === 403) return 'Only an administrator or general manager can change these settings.';
      if (message) return message;
    }

    return fallback;
  }
}
