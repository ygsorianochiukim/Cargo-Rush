import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';

import { InterviewSettings } from '../../models/interview/interview.model';
import { IdentityService } from '../../services/identity/identity.service';
import { InterviewService, interviewError } from '../../services/interview/interview.service';

@Component({
  selector: 'app-interview-configuration',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './configuration.page.html',
})
export class ConfigurationPage {
  private readonly api = inject(InterviewService);
  private readonly identity = inject(IdentityService);
  private readonly router = inject(Router);

  protected readonly settings = signal<InterviewSettings | null>(null);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly saved = signal(false);
  protected model = '';
  protected apiToken = '';
  protected removeToken = false;
  protected interviewEnabled = false;
  protected reviewEnabled = false;

  constructor() { void this.load(); }

  protected async load(): Promise<void> {
    await this.perform(async () => this.show(await this.api.settings()));
  }

  protected async save(): Promise<void> {
    await this.perform(async () => {
      this.show(await this.api.saveSettings({
        model: this.model.trim(), apiToken: this.apiToken.trim(), removeToken: this.removeToken,
        interviewEnabled: this.interviewEnabled, reviewEnabled: this.reviewEnabled,
      }));
      this.saved.set(true);
    });
  }

  protected async signOut(): Promise<void> {
    await this.perform(async () => {
      await firstValueFrom(this.identity.logout());
      await this.router.navigateByUrl('/');
    });
  }

  private async perform(action: () => Promise<void>): Promise<void> {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    this.saved.set(false);
    try { await action(); }
    catch (error) { this.error.set(interviewError(error, 'Could not complete the request. Try again.')); }
    finally { this.busy.set(false); }
  }

  private show(settings: InterviewSettings): void {
    this.model = settings.model;
    this.interviewEnabled = settings.interviewEnabled;
    this.reviewEnabled = settings.reviewEnabled;
    this.apiToken = '';
    this.removeToken = false;
    this.settings.set(settings);
  }
}
