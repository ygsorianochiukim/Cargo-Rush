import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { Modal } from '../../shared/modal';

interface JobPosition {
  id: string;
  name: string;
  job_description: string | null;
  qualifications: string[];
}

@Component({
  selector: 'app-job-positions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, Field, FormsModule, Modal, RouterLink],
  templateUrl: './job-positions.page.html',
})
export class JobPositionsPage {
  private readonly api = inject(ApiService);
  protected readonly positions = signal<JobPosition[] | null>(null);
  protected readonly selected = signal<JobPosition | null>(null);
  protected readonly loadError = signal(false);
  protected readonly saveError = signal('');
  protected readonly saved = signal('');
  protected readonly saving = signal(false);
  protected description = '';
  protected qualificationsText = '';

  constructor() {
    this.load();
  }

  protected load(): void {
    this.loadError.set(false);
    this.api.get<JobPosition[]>('job-positions').subscribe({
      next: (positions) => this.positions.set(positions),
      error: () => this.loadError.set(true),
    });
  }

  protected edit(position: JobPosition): void {
    this.description = position.job_description ?? '';
    this.qualificationsText = position.qualifications.join('\n');
    this.saveError.set('');
    this.selected.set(position);
  }

  protected save(position: JobPosition): void {
    if (this.saving()) return;
    const qualifications = this.qualificationsText.split(/\r?\n/)
      .map((line) => line.trim()).filter(Boolean);
    if (qualifications.length > 5 || qualifications.some((line) => Array.from(line).length > 80)) {
      this.saveError.set('Enter up to five qualifications with up to 80 characters each.');
      return;
    }

    this.saving.set(true);
    this.saveError.set('');
    this.api.patch<JobPosition>(`job-positions/${position.id}`, {
      job_description: this.description.trim() || null,
      qualifications,
    }).subscribe({
      next: (updated) => {
        this.positions.update((positions) => positions?.map((row) => row.id === updated.id ? updated : row) ?? null);
        this.saving.set(false);
        this.selected.set(null);
        this.saved.set(`Saved hiring details for ${updated.name}.`);
      },
      error: () => {
        this.saving.set(false);
        this.saveError.set('Could not save the hiring details. Try again.');
      },
    });
  }
}
