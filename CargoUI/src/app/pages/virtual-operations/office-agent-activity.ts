import { walkOfficePath } from './office-activity';
import type { AvatarPosture, FloorPoint, OfficePose } from './office-activity';

export const agentActivities = [
  { id: 'chat', label: 'Team chat', icon: '•••', spot: { x: 1135, y: 207 } },
  { id: 'coffee', label: 'Coffee break', icon: '☕', spot: { x: 1237, y: 168 } },
  { id: 'flowers', label: 'Water flowers', icon: '🌼', spot: { x: 1058, y: 202 } },
] as const;

export type AgentActivity = (typeof agentActivities)[number];
export type AgentPose = OfficePose & { posture: AvatarPosture };
export type AgentHome = FloorPoint & { posture: AvatarPosture; desk: { id: string; name: string } };

export interface AgentVisit {
  activity: AgentActivity;
  started: number;
  participants: { id: string; from: FloorPoint }[];
}

export const agentWalkTime = 3_000;
const activityTime = 4_800;
export const agentVisitTime = agentWalkTime * 2 + activityTime;
const cycleTime = 15_000;

export function startAgentVisit(
  activity: AgentActivity,
  agents: readonly AgentHome[],
  started: number,
  first: number,
): AgentVisit | null {
  const chat = activity.id === 'chat';
  if (agents.length < (chat ? 2 : 1)) return null;
  const participants = [agents[first % agents.length]];
  if (chat) participants.push(agents[(first + 1) % agents.length]);

  return {
    activity,
    started,
    participants: participants.map(({ desk, x, y }) => ({ id: desk.id, from: { x, y } })),
  };
}

export function automaticAgentVisit(agents: readonly AgentHome[], time: number, after = 0): AgentVisit | null {
  if (time < after) return null;
  const cycle = Math.floor((time - after) / cycleTime);
  const started = after + cycle * cycleTime + 2_400;
  if (time < started || time >= started + agentVisitTime) return null;
  const activities = agents.length < 2 ? agentActivities.slice(1) : agentActivities;
  return startAgentVisit(activities[cycle % activities.length], agents, started, cycle);
}

export function agentPose(
  agent: AgentHome,
  agents: readonly AgentHome[],
  visit: AgentVisit | null,
  time: number,
): AgentPose {
  const idle = {
    x: agent.x,
    y: agent.y,
    posture: agent.posture,
    label: agent.posture === 'working' ? 'Working at desk' : 'Checking in',
  };
  const index = visit?.participants.findIndex(({ id }) => id === agent.desk.id) ?? -1;
  if (!visit || index < 0 || time >= visit.started + agentVisitTime) return idle;

  const { activity, participants } = visit;
  const elapsed = Math.max(0, time - visit.started);
  const chat = activity.id === 'chat';
  const spot = { ...activity.spot, x: activity.spot.x + (chat ? (index === 0 ? -13 : 13) : 0) };
  const from = participants[index].from;
  const returnTime = agentWalkTime + activityTime;

  if (elapsed < agentWalkTime || elapsed >= returnTime) {
    const leaving = elapsed >= returnTime;
    const start = leaving ? spot : from;
    const end = leaving ? agent : spot;
    const aisle = activity.id === 'coffee' ? 151 : 187;
    const path = [start, { x: start.x, y: aisle }, { x: end.x, y: aisle }, end];
    const beat = leaving ? elapsed - returnTime : elapsed;
    return {
      ...walkOfficePath(path, beat / agentWalkTime),
      posture: 'standing',
      label: leaving ? 'Returning to desk' : `Heading to ${activity.label.toLowerCase()}`,
    };
  }

  const partner = chat
    ? agents.find(({ desk }) => desk.id === participants[1 - index].id)
    : undefined;
  return {
    ...spot,
    posture: chat ? 'talking' : activity.id === 'coffee' ? 'coffee' : 'watering',
    facing: (chat && index === 1) || activity.id === 'flowers' ? 'left' : 'right',
    icon: activity.icon,
    label: partner
      ? `Chatting with ${partner.desk.name}`
      : activity.id === 'flowers'
        ? 'Watering the flowers'
        : activity.label,
  };
}
