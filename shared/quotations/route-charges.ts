import { money } from './estimate';
import { routeFareCents } from './road-route';
import { pricesByDistance, pricesByWeight, routePricingMode, RouteRateSettings } from './route-rate-settings';

const quantity = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 });

interface RouteCharge {
  kind: 'distance' | 'weight';
  label: string;
  basis: string;
  cents: number;
}

export function hasRoutePricing(rate: RouteRateSettings): boolean {
  const mode = routePricingMode(rate);
  if (mode === 'hidden') return false;
  if (pricesByDistance(mode) && rate.quotation_per_km_cents === null) return false;
  if (pricesByWeight(mode) && rate.quotation_weight_tier == null) return false;
  return mode !== 'combined' || rate.quotation_distance_tier != null;
}

export function calculateRouteCharges(rate: RouteRateSettings, metres: number, grams: number | null) {
  if (!hasRoutePricing(rate)) return null;
  const mode = routePricingMode(rate);
  const weight = pricesByWeight(mode) ? rate.quotation_weight_tier : null;
  if (weight && grams === null) return null;

  const lines: RouteCharge[] = [];
  if (weight && grams !== null) {
    lines.push({ kind: 'weight', label: 'Starting weight charge', basis: `First ${quantity.format(weight.included_grams / 1000)} kg`, cents: weight.base_cents });
    const excess = grams - weight.included_grams;
    if (excess > 0) {
      lines.push({
        kind: 'weight',
        label: 'Excess weight charge',
        basis: `${quantity.format(excess / 1000)} kg × ${money.format(weight.per_kg_cents / 100)}/kg`,
        cents: Math.floor(excess / 1000) * weight.per_kg_cents + routeFareCents(excess % 1000, weight.per_kg_cents),
      });
    }
  }

  const perKm = rate.quotation_per_km_cents;
  const distance = rate.quotation_distance_tier;
  if (pricesByDistance(mode) && perKm !== null) {
    if (distance) {
      lines.push({ kind: 'distance', label: 'Starting distance charge', basis: `First ${quantity.format(distance.included_metres / 1000)} km`, cents: distance.base_cents });
    }
    const excess = Math.max(0, metres - (distance?.included_metres ?? 0));
    if (!distance || excess > 0) {
      lines.push({
        kind: 'distance',
        label: distance ? 'Excess distance charge' : 'Road distance charge',
        basis: `${quantity.format(excess / 1000)} km × ${money.format(perKm / 100)}/km`,
        cents: routeFareCents(excess, perKm),
      });
    }
  }

  return { lines, totalCents: lines.reduce((total, line) => total + line.cents, 0) };
}
