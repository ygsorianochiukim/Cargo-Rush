import type { CustomOfficeAgent } from '../../models/virtual-operations/office-agent.model';
import { aiWorkstations } from './office-furniture-layout';

const [dispatch, fleet, office, hr, finance] = [
  {
    id: 'dispatch',
    name: 'Dispatch Agent',
    summary: 'Trip planning, schedules, dispatch and deliveries',
    question: 'What needs attention in dispatch?',
  },
  {
    id: 'fleet',
    name: 'Fleet Agent',
    summary: 'Vehicles, drivers, maintenance and assets',
    question: 'How many trucks are available, unavailable, or traveling?',
  },
  {
    id: 'office',
    name: 'Office Agent',
    summary: 'General operations and cross-department questions',
    question: 'Give me a staffing and operations summary.',
  },
  { id: 'hr', name: 'HR Agent', summary: 'Employees, leave, performance and payroll', question: 'What employee or leave records can I review?' },
  { id: 'finance', name: 'Finance Agent', summary: 'Billing, payments, expenses and accounting', question: 'What needs attention in billing?' },
] as const;

const discord = {
  id: 'discord',
  name: 'Discord Assistant',
  summary: 'Discord connection and assistant status',
} as const;

export const builtInOfficeAgents = [dispatch, fleet, office, discord, hr, finance] as const;
type BuiltInDesk = (typeof builtInOfficeAgents)[number];
export type OfficeAgent = Exclude<BuiltInDesk, typeof discord>;
export type OfficeDesk = BuiltInDesk | CustomOfficeAgent;

const aiOfficeSeats = [
  ...aiWorkstations.map(({ seat }) => ({ ...seat, posture: 'working' as const })),
  ...[1025, 1101, 1177, 1253].map((x) => ({ x, y: 174, posture: 'standing' as const })),
  ...[1034, 1102, 1170].map((x) => ({ x, y: 223, posture: 'standing' as const })),
];

export const agentsPerPage = aiOfficeSeats.length;

export function officeAgentPage(desks: OfficeDesk[], page: number) {
  return desks.slice(page * agentsPerPage, (page + 1) * agentsPerPage).map((desk, index) => {
    const style = Array.from(desk.id).reduce((hash, character) => Math.imul(hash, 31) + character.charCodeAt(0), 0) >>> 0;
    return {
      desk,
      ...aiOfficeSeats[index],
      appearance: { hair: style % 4, skin: (style >>> 2) % 5, outfit: 1 + ((style >>> 5) % 5), accessory: (style >>> 8) % 4 },
    };
  });
}
