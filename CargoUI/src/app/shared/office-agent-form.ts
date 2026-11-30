import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { CustomOfficeAgent } from '../models/virtual-operations/office-agent.model';
import { ApiService } from '../services/shared/api.service';
import { Modal } from './modal';

interface DiscordServer {
  id: string;
  name: string;
}

@Component({
  selector: 'app-office-agent-form',
  imports: [FormsModule, Modal],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './office-agent-form.html',
})
export class OfficeAgentForm {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);

  readonly saved = output<CustomOfficeAgent>();

  protected readonly editing = signal<CustomOfficeAgent | null>(null);
  protected readonly open = signal(false);
  protected readonly name = signal('');
  protected readonly purpose = signal('');
  protected readonly guildId = signal('');
  protected readonly servers = signal<DiscordServer[]>([]);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly loadError = signal(false);
  protected readonly saveError = signal('');
  protected readonly canSave = computed(() =>
    !this.loading() && !this.saving() && !this.loadError()
      && !!this.name().trim() && !!this.purpose().trim()
      && (this.servers().some((server) => server.id === this.guildId())
        || (!this.editing() && !this.servers().length)),
  );

  show(agent: CustomOfficeAgent | null = null): void {
    this.editing.set(agent);
    this.name.set(agent?.name ?? '');
    this.purpose.set(agent?.purpose ?? '');
    this.guildId.set('');
    this.saveError.set('');
    this.open.set(true);
    this.loadServers();
  }

  protected loadServers(): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.loadError.set(false);
    this.api.get<DiscordServer[]>('virtual-operations/agents/discord-servers')
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.loading.set(false)))
      .subscribe({
        next: (servers) => {
          this.servers.set(servers);
          this.guildId.set(servers.length === 1 ? servers[0].id : '');
        },
        error: () => {
          this.servers.set([]);
          this.loadError.set(true);
        },
      });
  }

  protected save(): void {
    if (!this.canSave()) return;
    this.saving.set(true);
    this.saveError.set('');
    const agent = this.editing();
    const request = agent
      ? this.api.put<CustomOfficeAgent>(`virtual-operations/agents/${agent.id}/discord-server`, {
          discord_guild_id: this.guildId(),
        })
      : this.api.post<CustomOfficeAgent>('virtual-operations/agents', {
          name: this.name().trim(),
          purpose: this.purpose().trim(),
          discord_guild_id: this.guildId() || null,
        });
    request
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.saving.set(false)))
      .subscribe({
        next: (agent) => {
          this.open.set(false);
          this.saved.emit(agent);
        },
        error: (error: HttpErrorResponse) =>
          this.saveError.set(error.error?.message ?? 'Could not save the agent. Try again.'),
      });
  }
}
