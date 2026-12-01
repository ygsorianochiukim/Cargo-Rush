import { TestBed } from '@angular/core/testing';
import { expect, it, vi } from 'vitest';

import { agentsPerPage, builtInOfficeAgents } from './office-agents';
import { OfficeYard } from './office-yard';
import { agentPose, automaticAgentVisit } from './office-agent-activity';
import { officeAgentPage } from './office-agents';

it('shows named human avatars for built-in and saved agents and reveals agents on later pages', () => {
  const fixture = TestBed.createComponent(OfficeYard);
  fixture.componentRef.setInput('yard', { fleet: [], parked: [], traveling: 0 });
  fixture.componentRef.setInput('people', []);
  fixture.componentRef.setInput('agentsReady', true);
  fixture.componentRef.setInput('discordOnline', true);
  fixture.componentRef.setInput('agentDesks', [...builtInOfficeAgents]);
  fixture.detectChanges();

  const scene = fixture.nativeElement as HTMLElement;
  const names = () =>
    Array.from(scene.querySelectorAll('.agent-name'), (label) => label.textContent?.trim());
  expect(names()).toEqual(builtInOfficeAgents.map((agent) => agent.name));
  expect(scene.querySelectorAll('.agent-pin app-operations-avatar')).toHaveLength(
    builtInOfficeAgents.length,
  );

  const extra = Array.from(
    { length: agentsPerPage - builtInOfficeAgents.length + 1 },
    (_, index) => ({
      id: 'custom-' + index,
      name: 'Custom Agent ' + index,
      purpose: 'Test routing',
      prompt: null,
      discord_guild_id: null,
      discord_channel_id: null,
      discord_error: null,
    }),
  );
  fixture.componentRef.setInput('agentDesks', [...builtInOfficeAgents, ...extra]);
  fixture.detectChanges();
  expect(names()).toContain(extra[0].name);
  expect(names()).toHaveLength(agentsPerPage);

  const last = extra.at(-1)!;
  fixture.componentRef.setInput('focusedAgentId', last.id);
  fixture.detectChanges();
  expect(names()).toEqual([last.name]);
  const picked = vi.fn();
  fixture.componentInstance.deskSelected.subscribe(picked);
  scene.querySelector<HTMLButtonElement>('.agent-pin')!.click();
  expect(picked).toHaveBeenCalledWith(last);
});

it('pairs agents for an automatic chat and returns them to their desks', () => {
  const agents = officeAgentPage([...builtInOfficeAgents], 0);
  const [first, second] = agents;
  const time = 6_000;
  const visit = automaticAgentVisit(agents, time);

  expect(agentPose(first, agents, visit, time)).toMatchObject({
    posture: 'talking',
    label: `Chatting with ${second.desk.name}`,
  });
  expect(agentPose(second, agents, visit, time)).toMatchObject({
    posture: 'talking',
    facing: 'left',
  });
  expect(agentPose(first, agents, visit, 13_300)).toMatchObject({
    x: first.x,
    y: first.y,
    posture: 'working',
  });
});

it('stages a requested activity without motion and keeps the agent clickable', () => {
  const fixture = TestBed.createComponent(OfficeYard);
  fixture.componentRef.setInput('yard', { fleet: [], parked: [], traveling: 0 });
  fixture.componentRef.setInput('people', []);
  fixture.componentRef.setInput('agentsReady', true);
  fixture.componentRef.setInput('discordOnline', true);
  fixture.componentRef.setInput('agentDesks', [...builtInOfficeAgents]);
  fixture.detectChanges();

  const scene = fixture.nativeElement as HTMLElement;
  const buttons = [...scene.querySelectorAll('button')];
  scene.querySelector<HTMLElement>('.office-viewport')!.scrollTo = vi.fn();
  buttons.find((button) => button.textContent?.includes('Pause movement'))?.click();
  buttons.find((button) => button.textContent?.includes('Water flowers'))!.click();
  fixture.detectChanges();

  const agent = scene.querySelector<HTMLButtonElement>('[data-activity="Watering the flowers"]')!;
  expect(agent.querySelector('[data-posture="watering"]')).not.toBeNull();
  const picked = vi.fn();
  fixture.componentInstance.deskSelected.subscribe(picked);
  agent.click();
  expect(picked).toHaveBeenCalledWith(builtInOfficeAgents[0]);
});
