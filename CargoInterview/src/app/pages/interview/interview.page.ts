import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, ElementRef, afterEveryRender, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { TimeoutError } from 'rxjs';

import { Application, CandidateState, Position } from '../../models/interview/interview.model';
import { InterviewService, interviewError } from '../../services/interview/interview.service';

const storageKey = 'cargo-interview-id';

@Component({
  selector: 'app-interview',
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './interview.page.html',
})
export class InterviewPage {
  private readonly api = inject(InterviewService);
  private readonly element = inject<ElementRef<HTMLElement>>(ElementRef);
  private id = sessionStorage.getItem(storageKey);
  private focusTarget: string | null = null;
  private scrollToLatest = false;

  protected readonly positions = signal<Position[]>([]);
  protected readonly state = signal<CandidateState | null>(null);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly unconfirmedReply = signal('');
  protected readonly education = ['Secondary school', 'Vocational or technical', 'Some college', 'College degree', 'Postgraduate degree', 'Other'];
  protected readonly experienceRanges = ['None yet', 'Under 1 year', '1–3 years', '4–7 years', '8+ years'];
  protected readonly licenses = ['Current', 'Expired', 'In progress', 'None', 'Not applicable'];
  protected application = this.blankApplication();
  protected answer = '';

  constructor() {
    afterEveryRender(() => {
      if (this.scrollToLatest) {
        const chat = this.element.nativeElement.querySelector<HTMLElement>('.chat-history');
        if (chat) chat.scrollTop = chat.scrollHeight;
        this.scrollToLatest = false;
      }
      if (this.focusTarget) {
        this.element.nativeElement.querySelector<HTMLElement>(this.focusTarget)?.focus({ preventScroll: true });
        this.focusTarget = null;
      }
    });
    void this.resume();
  }

  protected async resume(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      if (this.id) {
        try {
          this.show(await this.api.candidate(this.id));
          return;
        } catch (error) {
          if (!(error instanceof HttpErrorResponse) || error.status !== 404) throw error;
          this.clearId();
        }
      }
      this.positions.set(await this.api.positions());
    } catch (error) {
      this.error.set(interviewError(error, 'Could not load your interview. Try again.'));
    } finally {
      this.busy.set(false);
      if (this.state()?.preparing) await this.loadNextQuestion();
    }
  }

  protected async begin(): Promise<void> {
    if (this.busy()) return;
    this.id ??= crypto.randomUUID();
    sessionStorage.setItem(storageKey, this.id);
    this.busy.set(true);
    this.error.set('');
    try {
      this.show(await this.api.begin(this.id, this.application));
      this.application = this.blankApplication();
    } catch (error) {
      this.error.set(interviewError(error, 'Could not start the interview. Try again.'));
    } finally {
      this.busy.set(false);
    }
  }

  protected async submitAnswer(): Promise<void> {
    const state = this.state();
    const reply = this.answer.trim();
    if (this.busy() || !this.id || !state?.question || !reply) return;
    this.scrollToLatest = true;
    this.busy.set(true);
    this.error.set('');
    this.unconfirmedReply.set('');
    try {
      this.show(await this.api.answer(this.id, state.answered, reply));
      this.answer = '';
    } catch (error) {
      const timedOut = error instanceof TimeoutError;
      if (timedOut || (error instanceof HttpErrorResponse && [0, 409, 502, 503, 504].includes(error.status))) {
        try {
          const latest = await this.api.candidate(this.id);
          if (latest.completed || latest.transcript?.[state.answered]?.answer === reply) {
            this.answer = '';
            this.show(latest);
            return;
          }
          if (latest.answered > state.answered) {
            this.show(latest);
            this.unconfirmedReply.set(reply);
            this.error.set('The conversation moved on. Check the latest question before sending your draft.');
            return;
          }
        } catch {
          // Keep the draft answer available when the session cannot be reloaded.
        }
      }
      this.focusTarget = '#answer';
      this.unconfirmedReply.set(reply);
      this.scrollToLatest = true;
      this.error.set(interviewError(error, timedOut ? 'The reply took too long to send. Your draft is here. Try again.' : 'Could not send your reply. Try again.'));
    } finally {
      this.busy.set(false);
      if (this.state()?.preparing) await this.loadNextQuestion();
    }
  }

  protected async loadNextQuestion(): Promise<void> {
    const state = this.state();
    if (this.busy() || !this.id || !state?.preparing) return;
    this.busy.set(true);
    this.error.set('');
    try {
      this.show(await this.api.nextQuestion(this.id, state.answered));
    } catch {
      try {
        const latest = await this.api.candidate(this.id);
        if (!latest.preparing) {
          this.show(latest);
          return;
        }
      } catch {
        // The saved reply stays in the conversation while the API is unavailable.
      }
      this.error.set('Your reply was saved. The next question is taking longer than expected.');
    } finally {
      this.busy.set(false);
    }
  }

  protected sendOnEnter(event: KeyboardEvent): void {
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;
    event.preventDefault();
    void this.submitAnswer();
  }

  protected startNew(): void {
    this.clearId();
    this.state.set(null);
    this.focusTarget = '#application-title';
    void this.resume();
  }

  private clearId(): void {
    this.id = null;
    sessionStorage.removeItem(storageKey);
  }

  private show(state: CandidateState): void {
    this.focusTarget = state.completed ? '#complete-title' : '#answer';
    this.scrollToLatest = true;
    this.state.set(state);
  }

  private blankApplication(): Application & { acknowledged: boolean } {
    return {
      name: '', email: '', phone: '', role: '', education: '', school: '', years: '', experience: '',
      licenseStatus: '', licenseClass: '', licenseExpiry: '', acknowledged: false,
    };
  }
}
