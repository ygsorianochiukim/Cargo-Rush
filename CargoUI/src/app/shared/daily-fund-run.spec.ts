import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { of, Subject, throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { DailyFundDelivery } from '../models/assistant/assistant.model';
import { IdentityService } from '../services/identity/identity.service';
import { ApiService } from '../services/shared/api.service';
import { DailyFundRun } from './daily-fund-run';
import { DiscordBotSettings } from './discord-bot-settings';

const endpoint = 'automation/bots/discord/daily-funds';
const preview = {
  date: '2026-12-30', channel: 'finance-approvals', preview_key: 'snapshot',
  lines: ['**Cash on hand**', 'Remaining cash · **₱800.00**'],
};

function setup(email: string | null = null, ready = false) {
  const post = vi.fn().mockReturnValueOnce(of({ ...preview, email, email_ready: ready }));
  TestBed.configureTestingModule({ providers: [{ provide: ApiService, useValue: { post } }] });
  const fixture = TestBed.createComponent(DailyFundRun);
  const page: HTMLElement = fixture.nativeElement;
  fixture.detectChanges();
  const click = (label: string) => {
    const button = [...page.querySelectorAll('button')].find(btn => btn.textContent?.trim() === label);
    expect(button).toBeDefined();
    button!.click();
    fixture.detectChanges();
  };
  return { post, fixture, page, click };
}

it('saves only the changed email and hides manual delivery until settings are saved', () => {
  const settings = {
    enabled: true, discord_finance_actions: true, discord_budget_channel_id: '123',
    daily_funds_email: 'finance@example.com', daily_funds_email_ready: true, manual_daily_funds: true,
  };
  const put = vi.fn((_path: string, changes: object) => of({ ...settings, ...changes }));
  TestBed.configureTestingModule({ providers: [
    { provide: IdentityService, useValue: { can: () => false } },
    { provide: ApiService, useValue: { get: () => of(settings), put } },
  ] });
  const fixture = TestBed.createComponent(DiscordBotSettings);
  fixture.componentInstance.refresh();
  fixture.detectChanges();
  const page: HTMLElement = fixture.nativeElement;
  const input = page.querySelector<HTMLInputElement>('input[type=email]')!;
  expect(input.value).toBe('finance@example.com');
  for (const email of ['new@example.com', '']) {
    input.value = email;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(page.textContent).not.toContain('Run now');
    const save = [...page.querySelectorAll('button')].find(btn => btn.textContent?.includes('Save Discord and report settings'))!;
    save.click();
    fixture.detectChanges();
    expect(put).toHaveBeenLastCalledWith('automation/bots/discord', { daily_funds_email: email || null });
    expect(page.textContent).toContain('Run now');
  }
});

it('previews only and requires confirmation before sending the same snapshot once', () => {
  const { post, fixture, page, click } = setup();
  const send = new Subject<DailyFundDelivery>();
  post.mockReturnValueOnce(send);
  expect(post).not.toHaveBeenCalled();
  click('Run now');
  expect(post).toHaveBeenCalledExactlyOnceWith(endpoint, { action: 'preview', period: 'today' });
  expect(page.textContent).toContain('#finance-approvals');
  expect(page.textContent).toContain('Remaining cash · ₱800.00');
  click('Send to Discord');
  click('Sending…');
  expect(post).toHaveBeenCalledTimes(2);
  expect(post).toHaveBeenLastCalledWith(endpoint, { action: 'send', period: 'today', preview_key: 'snapshot' });
  const url = 'https://discord.com/channels/1/2/3';
  send.next({ changes: 0, message_url: url, email_status: 'disabled', discord_failed: false });
  send.complete();
  fixture.detectChanges();
  expect(page.querySelector('a')?.href).toBe(url);
  expect(page.textContent).toContain('already up to date');
  expect(page.textContent).not.toContain('Send to Discord');
});

it('shows the saved recipient before sending and reports independent delivery results', () => {
  const email = 'finance@example.com';
  const { post, page, click } = setup(email, true);
  post.mockReturnValueOnce(of({ changes: 0, discord_failed: true, email_status: 'sent' }));
  click('Run now');
  expect(page.textContent).toContain(email);
  click('Send to Discord and email');
  expect(post).toHaveBeenLastCalledWith(endpoint, {
    action: 'send', period: 'today', preview_key: 'snapshot', confirm_email: email,
  });
  expect(page.textContent).toContain('Email accepted for delivery');
  expect(page.textContent).toContain('Discord delivery unconfirmed');
  expect(page.textContent).not.toContain('already up to date');
});

it('offers Discord alone if email is unavailable', () => {
  const { page, click } = setup('finance@example.com');
  click('Run now');
  expect(page.textContent).toContain('Email unavailable');
  expect(page.textContent).not.toContain('Send to Discord and email');
});

it('clears a preview on cancel or date change and asks for a fresh one after a conflict', () => {
  const { post, fixture, page, click } = setup();
  post.mockReturnValueOnce(of(preview)).mockReturnValueOnce(of(preview)).mockReturnValueOnce(
    throwError(() => new HttpErrorResponse({ status: 409, error: { message: 'Report changed' } })),
  );
  click('Run now');
  click('Cancel');
  expect(page.textContent).not.toContain('Send to Discord');
  click('Run now');
  const day = page.querySelector('select')!;
  day.value = 'yesterday';
  day.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  expect(page.textContent).not.toContain('Send to Discord');
  click('Run now');
  expect(post).toHaveBeenLastCalledWith(endpoint, { action: 'preview', period: 'yesterday' });
  click('Send to Discord');
  expect(page.querySelector('[role=alert]')?.textContent).toContain('Report changed');
  expect(page.textContent).not.toContain('Send to Discord');
});
