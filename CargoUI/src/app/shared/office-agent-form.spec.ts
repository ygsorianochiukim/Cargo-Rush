import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../services/shared/api.service';
import { OfficeAgentForm } from './office-agent-form';

it('allows the agent to be saved when Discord has reported no servers', async () => {
  const api = {
    get: vi.fn(() => of([])),
    post: vi.fn(() => of({ id: 'agent' })),
  };
  TestBed.configureTestingModule({ providers: [{ provide: ApiService, useValue: api }] });
  const fixture = TestBed.createComponent(OfficeAgentForm);
  fixture.componentInstance.show();
  fixture.detectChanges();
  await fixture.whenStable();

  const form = (fixture.nativeElement as HTMLElement).querySelector('form')!;
  const name = form.querySelector('input')!;
  const purpose = form.querySelector('textarea')!;
  name.value = 'Test agent';
  name.dispatchEvent(new Event('input'));
  purpose.value = 'Test the functionality';
  purpose.dispatchEvent(new Event('input'));
  fixture.detectChanges();

  expect(form.querySelector<HTMLButtonElement>('button[type="submit"]')!.disabled).toBe(false);
  form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
  expect(api.post).toHaveBeenCalledWith('virtual-operations/agents', {
    name: 'Test agent',
    purpose: 'Test the functionality',
    prompt: null,
    discord_guild_id: null,
  });
});

it('loads and saves an agent’s instructions without fetching Discord servers', async () => {
  const api = {
    get: vi.fn(),
    put: vi.fn(() => of({ id: 'agent' })),
  };
  TestBed.configureTestingModule({ providers: [{ provide: ApiService, useValue: api }] });
  const fixture = TestBed.createComponent(OfficeAgentForm);
  fixture.componentInstance.configure({
    id: 'agent',
    name: 'Dispatch agent',
    purpose: 'Summarize dispatch',
    prompt: 'List the counts',
    discord_guild_id: null,
    discord_channel_id: null,
    discord_error: null,
  });
  fixture.detectChanges();
  await fixture.whenStable();

  const form = (fixture.nativeElement as HTMLElement).querySelector('form')!;
  const prompt = form.querySelector<HTMLTextAreaElement>('textarea[name="prompt"]')!;
  expect(prompt.value).toBe('List the counts');
  prompt.value = 'Start with overdue trips';
  prompt.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
  expect(api.get).not.toHaveBeenCalled();
  expect(api.put).toHaveBeenCalledWith('virtual-operations/agents/agent', {
    purpose: 'Summarize dispatch',
    prompt: 'Start with overdue trips',
  });
});
