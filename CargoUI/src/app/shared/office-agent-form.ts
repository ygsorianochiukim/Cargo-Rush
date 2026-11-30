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

type AgentFormMode = 'create' | 'configure' | 'discord';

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
  protected readonly mode = signal<AgentFormMode>('create');
  protected readonly open = signal(false);
  protected readonly name = signal('');
  protected readonly purpose = signal('');
  protected readonly prompt = signal('');
  protected readonly guildId = signal('');
  protected readonly servers = signal<DiscordServer[]>([]);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly loadError = signal(false);
  protected readonly saveError = signal('');
  protected readonly title = computed(() => ({
    create: 'Add AI agent',
    configure: 'Configure AI agent',
    discord: 'Choose Discord server',
  })[this.mode()]);
  protected readonly canSave = computed(() => {
    if (this.saving()) return false;
    if (this.mode() === 'configure') return !!this.purpose().trim();
    if (this.loading() || this.loadError()) return false;

    const serverSelected = this.servers().some((server) => server.id === this.guildId());
    return this.mode() === 'discord'
      ? serverSelected
      : !!this.name().trim() && !!this.purpose().trim() && (serverSelected || !this.servers().length);
  });

  show(): void {
    this.openForm('create', null);
  }

  configure(agent: CustomOfficeAgent): void {
    this.openForm('configure', agent);
  }

  chooseServer(agent: CustomOfficeAgent): void {
    this.openForm('discord', agent);
  }

  private openForm(mode: AgentFormMode, agent: CustomOfficeAgent | null): void {
    this.mode.set(mode);
    this.editing.set(agent);
    this.name.set(agent?.name ?? '');
    this.purpose.set(agent?.purpose ?? '');
    this.prompt.set(agent?.prompt ?? '');
    this.guildId.set('');
    this.saveError.set('');
    this.open.set(true);
    if (mode !== 'configure') this.loadServers();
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
    this.saveRequest()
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

  private saveRequest() {
    const instructions = { purpose: this.purpose().trim(), prompt: this.prompt().trim() || null };
    const agent = this.editing();
    if (!agent) {
      return this.api.post<CustomOfficeAgent>('virtual-operations/agents', {
        name: this.name().trim(),
        ...instructions,
        discord_guild_id: this.guildId() || null,
      });
    }

    const path = `virtual-operations/agents/${agent.id}`;
    return this.mode() === 'discord'
      ? this.api.put<CustomOfficeAgent>(path + '/discord-server', { discord_guild_id: this.guildId() })
      : this.api.put<CustomOfficeAgent>(path, instructions);
  }
}
