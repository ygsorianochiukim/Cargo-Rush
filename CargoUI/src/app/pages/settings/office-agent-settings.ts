import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { EMPTY, Subject, catchError, merge, switchMap, timer } from 'rxjs';

import { CustomOfficeAgent } from '../../models/virtual-operations/office-agent.model';
import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { OfficeAgentForm } from '../../shared/office-agent-form';
import { builtInOfficeAgents } from '../virtual-operations/office-agents';

@Component({
  selector: 'app-office-agent-settings',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, OfficeAgentForm, RouterLink],
  templateUrl: './office-agent-settings.html',
})
export class OfficeAgentSettings {
  private readonly api = inject(ApiService);
  private readonly refreshAgents = new Subject<void>();
  protected readonly officeAgents = signal<CustomOfficeAgent[] | null>(null);
  protected readonly builtInOfficeAgents = builtInOfficeAgents;
  protected readonly officeAgentsError = signal('');
  protected readonly savedAgentName = signal('');

  constructor() {
    merge(timer(0, 15_000), this.refreshAgents)
      .pipe(
        switchMap(() => this.api.get<CustomOfficeAgent[]>('virtual-operations/agents').pipe(
          catchError(() => {
            this.officeAgentsError.set('Could not refresh the Virtual Office agents.');
            return EMPTY;
          }),
        )),
        takeUntilDestroyed(),
      )
      .subscribe((agents) => {
        this.officeAgents.set(agents);
        this.officeAgentsError.set('');
      });
  }

  protected agentSaved(agent: CustomOfficeAgent): void {
    this.savedAgentName.set(agent.name);
    this.refreshAgents.next();
  }
}
