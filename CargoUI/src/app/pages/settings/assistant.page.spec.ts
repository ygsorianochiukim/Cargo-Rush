import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { routes } from '../../app.routes';
import { AssistantSettings, AssistantSettingsPayload } from '../../models/assistant/assistant.model';
import { AssistantService } from '../../services/assistant/assistant.service';
import { IdentityService } from '../../services/identity/identity.service';
import { DeveloperSettingsPage } from './developer-settings.page';

it('keeps edits across Assistant Settings categories and saves a combined update', async () => {
  const settings: AssistantSettings = {
    enabled: true, provider: 'deepseek', model: null, model_in_use: 'deepseek-chat', thinking: false,
    has_key: false, key_hint: null, has_discord_token: false, discord_token_hint: null,
    bot_role: 'accountant', providers: [{ value: 'deepseek', label: 'DeepSeek', default_model: 'deepseek-chat' }],
    bot_roles: ['accountant', 'administrator'], discord_status: null,
    token: { issued: false, created_at: null, last_used_at: null }, discord_users: [], pairings: [],
  };
  const save = vi.fn((changes: AssistantSettingsPayload) => of({
    ...settings, model: changes.llm_model ?? null, bot_role: changes.bot_role ?? settings.bot_role, has_discord_token: true,
  }));
  const legacy = routes.find((route) => route.children)?.children?.find((route) => route.path === 'assistant-settings');
  TestBed.configureTestingModule({ providers: [
    provideRouter([legacy!, { path: 'settings', component: DeveloperSettingsPage }]),
    { provide: IdentityService, useValue: {
      has: (permission: string) => permission === 'company.manage', me: () => ({ permissions: ['company.manage'] }),
    } },
    { provide: AssistantService, useValue: { settings: () => of(settings), save } },
  ] });
  const harness = await RouterTestingHarness.create('/assistant-settings?category=assistant-and-ai');
  const page = harness.routeNativeElement!;
  const panel = () => page.querySelector<HTMLElement>('section[aria-labelledby="assistant-category-heading"]')!;
  const input = (element: HTMLInputElement, value: string) => {
    element.value = value;
    element.dispatchEvent(new Event('input'));
  };

  expect(panel().textContent).toContain('Provider and model');
  expect(panel().textContent).not.toContain('Connection status');
  input(panel().querySelector<HTMLInputElement>('input[type="text"]')!, 'custom-model');

  await harness.navigateByUrl('/settings?category=assistant&section=discord-connection');
  expect(panel().textContent).toContain('Connection status');
  expect(panel().textContent).not.toContain('Provider and model');
  input(panel().querySelector<HTMLInputElement>('input[type="password"]')!, 'test-token');

  await harness.navigateByUrl('/settings?category=assistant&section=access-and-permissions');
  expect(panel().textContent).toContain('Allowed Discord users');
  expect(panel().textContent).not.toContain('Connection status');
  const role = panel().querySelector<HTMLSelectElement>('select')!;
  role.value = 'administrator';
  role.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  [...panel().querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Save changes')!.click();
  expect(save).toHaveBeenCalledExactlyOnceWith({
    enabled: true, llm_provider: 'deepseek', llm_model: 'custom-model', llm_thinking: false,
    bot_role: 'administrator', discord_token: 'test-token',
  });
});
