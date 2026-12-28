import { fmt } from './format';
import { BillingCutoff } from '../models/billing/billing.model';

export type CutoffForRow<T> = (row: T) => Pick<BillingCutoff, 'start' | 'end'> | null | undefined;

export function groupByCutoff<T>(rows: readonly T[], cutoffFor: CutoffForRow<T> | null) {
  const groups = new Map<string, { key: string; label: string; rows: T[] }>();

  for (const row of rows) {
    const cutoff = cutoffFor?.(row);
    const key = cutoff ? `${cutoff.start}/${cutoff.end}` : '';
    let group = groups.get(key);
    if (!group) {
      group = { key, label: cutoff ? `Cut-off ${cutoffRange(cutoff.start, cutoff.end)}` : 'No cut-off', rows: [] };
      groups.set(key, group);
    }
    group.rows.push(row);
  }

  return [...groups.values()].sort((a, b) => b.key.localeCompare(a.key));
}

export function cutoffDate(date: string): string {
  return fmt.date(`${date}T00:00:00`);
}

export function cutoffRange(start: string, end: string): string {
  return `${cutoffDate(start)} – ${cutoffDate(end)}`;
}
