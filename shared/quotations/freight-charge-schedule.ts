import schedules from '../../CargoApi/resources/data/freight-additional-charges.json';
import type { Mode } from './rates';

export interface ChargeGroup {
  title: string;
  has_unset_rates?: boolean;
  terms: { label: string; charges: { when: string; rate: string; freight_bp?: number | null }[] }[];
  note?: string | null;
}

export function publishedFreightCharges(mode: Exclude<Mode, 'truck'>): ChargeGroup[] {
  return schedules[mode].map(({ title, rows }) => ({
    title,
    terms: rows.map(([label, when, rate]) => ({ label, charges: [{ when, rate }] })),
  }));
}
