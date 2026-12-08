import { TestBed } from '@angular/core/testing';
import { TimeoutError } from 'rxjs';
import { afterEach, expect, it, vi } from 'vitest';

import { InterviewService } from '../../services/interview/interview.service';
import { InterviewPage } from './interview.page';

const key = 'cargo-interview-id';

afterEach(() => sessionStorage.removeItem(key));

it('restores the conversation, sends a reply, and keeps the transcript visible after submission', async () => {
  const id = '126434a6-86c2-4a51-9e35-ad9a2955e4ab';
  sessionStorage.setItem(key, id);
  const transcript = [
    { competency: 'Safety', prompt: 'What did you do about the defect?', answer: 'I stopped the truck.' },
  ];
  const candidate = vi.fn(async () => ({
    role: 'Driver', reference: 'CR-126434A6', answered: 1, total: 2, completed: false,
    transcript,
    question: { competency: 'Follow-up', prompt: 'How did you check the repair?' },
  }));
  const answer = vi.fn(async () => ({
    role: 'Driver', reference: 'CR-126434A6', answered: 2, total: 2, completed: true, question: null,
    transcript: [...transcript, {
      competency: 'Follow-up', prompt: 'How did you check the repair?', answer: 'The mechanic signed it off.',
    }],
  }));
  TestBed.configureTestingModule({ providers: [{ provide: InterviewService, useValue: { candidate, answer } }] });
  const fixture = TestBed.createComponent(InterviewPage);
  await fixture.whenStable();
  const root = fixture.nativeElement as HTMLElement;
  expect(candidate).toHaveBeenCalledWith(id);
  expect([...root.querySelectorAll('.chat-message p')].map((p) => p.textContent)).toEqual([
    'What did you do about the defect?', 'I stopped the truck.', 'How did you check the repair?',
  ]);

  const field = root.querySelector<HTMLTextAreaElement>('#answer')!;
  field.value = 'The mechanic signed it off.';
  field.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true }));
  expect(answer).not.toHaveBeenCalled();
  field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
  await fixture.whenStable();

  expect(answer).toHaveBeenCalledWith(id, 1, 'The mechanic signed it off.');
  expect(root.textContent).toContain('The mechanic signed it off.');
  expect(root.textContent).toContain('Interview submitted');
  expect(root.textContent).toContain('CR-126434A6');
});

it.each([true, false])('recovers a timed-out end command when it reached the server (%s)', async (saved) => {
  const id = '126434a6-86c2-4a51-9e35-ad9a2955e4ab';
  sessionStorage.setItem(key, id);
  const state = {
    role: 'Helper', reference: 'CR-126434A6', answered: 0, total: 4, completed: false,
    transcript: [],
    question: { competency: 'Experience', prompt: 'What experience prepared you for this role?' },
  };
  const candidate = vi.fn().mockResolvedValueOnce(state).mockResolvedValue(
    saved ? { ...state, completed: true, question: null } : state,
  );
  const answer = vi.fn().mockRejectedValue(new TimeoutError());
  TestBed.configureTestingModule({ providers: [{ provide: InterviewService, useValue: { candidate, answer } }] });
  const fixture = TestBed.createComponent(InterviewPage);
  await fixture.whenStable();
  const root = fixture.nativeElement as HTMLElement;
  const field = root.querySelector<HTMLTextAreaElement>('#answer')!;
  field.value = 'end interview';
  field.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  const button = root.querySelector<HTMLButtonElement>('button[type="submit"]')!;
  button.click();
  await fixture.whenStable();

  expect(answer).toHaveBeenCalledWith(id, 0, 'end interview');
  expect(candidate).toHaveBeenCalledTimes(2);
  if (saved) {
    expect(root.textContent).toContain('Interview submitted');
    expect(root.querySelector('#answer')).toBeNull();
  } else {
    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Your draft is here');
    expect(root.querySelector('.chat-message.applicant')?.textContent).toContain('Delivery unconfirmed');
    expect(field.value).toBe('end interview');
    expect(field.readOnly).toBe(false);
    expect(button.disabled).toBe(false);
  }
});

it('shows the saved reply while the next question is still being prepared', async () => {
  const id = '126434a6-86c2-4a51-9e35-ad9a2955e4ab';
  sessionStorage.setItem(key, id);
  const question = { competency: 'Experience', prompt: 'What experience prepared you for this role?' };
  const state = { role: 'Helper', answered: 0, total: 4, completed: false, transcript: [], question };
  const saved = {
    ...state, answered: 1, preparing: true, question: null,
    transcript: [{ ...question, answer: 'I helped load deliveries.' }],
  };
  const next = {
    ...saved, preparing: false,
    question: { competency: 'Safety', prompt: 'How did you check the load?' },
  };
  let deliverQuestion!: (value: typeof next) => void;
  const pending = new Promise<typeof next>(resolve => { deliverQuestion = resolve; });
  const candidate = vi.fn().mockResolvedValue(state);
  const answer = vi.fn().mockResolvedValue(saved);
  const nextQuestion = vi.fn().mockReturnValue(pending);
  TestBed.configureTestingModule({ providers: [{ provide: InterviewService, useValue: { candidate, answer, nextQuestion } }] });
  const fixture = TestBed.createComponent(InterviewPage);
  await fixture.whenStable();
  const root = fixture.nativeElement as HTMLElement;
  const field = root.querySelector<HTMLTextAreaElement>('#answer')!;
  field.value = 'I helped load deliveries.';
  field.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  root.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await fixture.whenStable();

  expect(nextQuestion).toHaveBeenCalledWith(id, 1);
  expect([...root.querySelectorAll('.chat-message.applicant p')].map((p) => p.textContent)).toEqual(['I helped load deliveries.']);
  expect(root.textContent).toContain('The interviewer is preparing a reply');

  deliverQuestion(next);
  await pending;
  await fixture.whenStable();
  expect(root.textContent).toContain('I helped load deliveries.');
  expect(root.textContent).toContain('How did you check the load?');
  expect(root.querySelector<HTMLTextAreaElement>('#answer')?.value).toBe('');
});
