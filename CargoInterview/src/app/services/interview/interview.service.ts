import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom, timeout } from 'rxjs';

import { Application, CandidateState, Decision, InterviewDetails, InterviewSettings, InterviewSummary, Position } from '../../models/interview/interview.model';
import { ApiService } from '../shared/api.service';

@Injectable({ providedIn: 'root' })
export class InterviewService {
  private readonly api = inject(ApiService);

  positions() { return firstValueFrom(this.api.get<Position[]>('interview/positions')); }
  candidate(id: string) {
    return firstValueFrom(this.api.get<CandidateState>(`interview/sessions/${id}`).pipe(timeout(5000)));
  }
  begin(id: string, application: Application & { acknowledged: boolean }) {
    return firstValueFrom(this.api.put<CandidateState>(`interview/sessions/${id}`, application));
  }
  answer(id: string, index: number, answer: string) {
    return firstValueFrom(this.api.post<CandidateState>(`interview/sessions/${id}/answers`, { index, answer, deferFollowUp: true }).pipe(timeout(10000)));
  }
  nextQuestion(id: string, index: number) {
    return firstValueFrom(this.api.post<CandidateState>(`interview/sessions/${id}/next-question`, { index }).pipe(timeout(8000)));
  }
  queue(page: number) {
    return firstValueFrom(this.api.envelope<{ aiAvailable: boolean; interviews: InterviewSummary[] }>('interview/review', { page }));
  }
  review(id: string) { return firstValueFrom(this.api.get<InterviewDetails>(`interview/review/${id}`)); }
  assess(id: string) { return firstValueFrom(this.api.post<InterviewDetails>(`interview/review/${id}/assessment`, {})); }
  decide(id: string, decision: Decision, note: string) {
    return firstValueFrom(this.api.post<InterviewDetails>(`interview/review/${id}/decision`, { decision, note }));
  }
  settings() { return firstValueFrom(this.api.get<InterviewSettings>('interview/configuration')); }
  saveSettings(values: Omit<InterviewSettings, 'apiTokenSet'> & { apiToken: string; removeToken: boolean }) {
    return firstValueFrom(this.api.put<InterviewSettings>('interview/configuration', values));
  }
}

export function interviewError(error: unknown, fallback: string): string {
  if (!(error instanceof HttpErrorResponse) || error.status >= 500 && error.status !== 502 && error.status !== 503) return fallback;
  const validation = error.error?.errors as Record<string, string[]> | undefined;
  return (validation && Object.values(validation)[0]?.[0]) || error.error?.message || fallback;
}
