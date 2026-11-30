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
    discord_guild_id: null,
  });
});
