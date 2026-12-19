const TRUCKING_MODE = { id: 'truck', label: 'Trucking' } as const;

export const MODES = [
  { id: 'air', label: 'Air freight' },
  { id: 'land', label: 'Land freight' },
  { id: 'sea', label: 'Sea freight' },
  TRUCKING_MODE,
] as const;

export type Mode = typeof MODES[number]['id'];

export function freightCategory(id: string | null) {
  return MODES.find((mode) => mode.id === id) ?? TRUCKING_MODE;
}

export type Direction = 'outbound' | 'inbound';
type Basis = 'weight' | 'volume' | 'roro-weight' | 'trip';

export interface Service {
  mode: Mode;
  id: string;
  label: string;
  basis: Basis;
  inbound: boolean;
  leadTime?: string;
}

export const SERVICES: readonly Service[] = [
  { mode: 'air', id: 'general', label: 'General cargo', basis: 'weight', inbound: true, leadTime: '4–5 days' },
  { mode: 'air', id: 'express', label: 'Express cargo', basis: 'weight', inbound: true, leadTime: '1–3 days' },
  { mode: 'sea', id: 'lcl-door', label: 'LCL · Door to door', basis: 'volume', inbound: true },
  { mode: 'sea', id: 'lcl-pier', label: 'LCL · Pier to pier', basis: 'volume', inbound: false },
  { mode: 'sea', id: 'roro-cbm', label: 'RoRo · Door to door by volume', basis: 'volume', inbound: true },
  { mode: 'sea', id: 'roro-kg', label: 'RoRo · Door to door by weight', basis: 'roro-weight', inbound: true },
  { mode: 'land', id: 'land-branch', label: 'Door to branch', basis: 'weight', inbound: true, leadTime: '1–4 days from loading confirmation' },
  { mode: 'land', id: 'land-door', label: 'Door to door', basis: 'weight', inbound: true },
  { mode: 'truck', id: 'l300', label: 'L300', basis: 'trip', inbound: false },
  { mode: 'truck', id: '6w', label: '6-wheeler', basis: 'trip', inbound: false },
];

export interface Lane {
  id: string;
  place: string;
  area: string;
  minimum: number;
  unitRate: number;
  bulkRate?: number;
  km?: number;
  page: number;
}

export type RateCatalog = Readonly<Record<string, readonly Lane[]>>;

export const SOURCES: Record<Mode, string> = {
  air: 'Air Freight · 001',
  sea: 'Sea Freight LCL · 002',
  land: 'Land Freight · 003',
  truck: 'Trucking · 004',
};

export const TERMS: Record<Mode, string[]> = {
  air: [
    'General cargo takes 4–5 days and express cargo 1–3 days. Inbound lead times start at flight confirmation. Outer delivery areas add 3–4 days and require approval.',
    'Pickup, delivery and pullout are weight-limited. Outside-Manila trucking and out-of-area delivery are billed separately when approved.',
    'Confirm current fuel surcharge, crating, perishable handling, storage, facilitation, inspection, escort, labor, repacking or return charges when applicable.',
  ],
  sea: [
    'Door-to-door LCL and RoRo are published in both directions. Pier-to-pier LCL is published from Manila.',
    'The temporary fuel increase (TFI) is adjusted on Mondays. Annex A gives LCL tiers for Visayas and Mindanao. Confirm the current percentage for the selected route.',
    'Confirm outside-area delivery and any crating, storage, break bulk, fragile, labor, handling, return, or other accessorial charges.',
  ],
  land: [
    'Published branch and door rates apply in both directions. Door-to-branch lead time is 1–4 days after loading confirmation and return to shipper is unavailable for that service.',
    'Fuel adjustment changes weekly. Confirm outside-Manila trucking, outer delivery, storage, labor, special handling, refunds and return charges when applicable.',
  ],
  truck: [
    'Published base rates cover one drop from Manila on an L300 or 6-wheeler. Far-flung extra drops require approval.',
    'Confirm charges for waiting time, demurrage, backload, pullout, permits, parking, diversions and cancellations before issuing a final quotation.',
  ],
};

export function routeLabel(service: Service, lane: Lane, direction: Direction): string {
  const manila = service.mode === 'air' && (direction === 'inbound' || service.id === 'express')
    ? 'Manila Airport' : 'Manila';
  return direction === 'inbound' ? `${lane.place} → ${manila}` : `${manila} → ${lane.place}`;
}

export function fuelTier(service: Service, lane: Lane, diesel: number): number | null {
  const ceilings = [58, 75, 85, 95, 105, 115, 125, 135, 145, 155, 165, 175, 185, 195, 205, 215];
  const tier = ceilings.findIndex((ceiling) => Math.floor(diesel) <= ceiling);
  if (tier === -1 || diesel < 50 || diesel > 215) return null;
  if (service.mode === 'land') return 15 + tier * 2;
  if (service.mode === 'sea' && service.id.startsWith('lcl-')) {
    if (lane.area === 'Visayas') return 15 + tier * 2;
    if (lane.area === 'Mindanao') return 19 + tier * 2;
  }
  return null;
}
