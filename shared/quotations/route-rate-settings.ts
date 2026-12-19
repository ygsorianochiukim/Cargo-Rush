import { money } from './estimate';

export type RoutePricingMode = 'distance' | 'weight' | 'combined' | 'hidden';

export interface RouteRateSettings {
  quotation_pricing_mode?: RoutePricingMode | null;
  quotation_per_km_cents: number | null;
  quotation_distance_tier?: { included_metres: number; base_cents: number } | null;
  quotation_weight_tier?: { included_grams: number; base_cents: number; per_kg_cents: number } | null;
}

export interface NewRouteVehicle extends RouteRateSettings {
  name: string;
  cbm: number;
}

export type RouteRateChange = Partial<RouteRateSettings> & { id: string };

export const maxRouteWeightKg = 100_000;
const quantity = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 3 });

export function routePricingMode(settings: RouteRateSettings): RoutePricingMode {
  if (settings.quotation_pricing_mode) return settings.quotation_pricing_mode;
  if (settings.quotation_weight_tier) return 'weight';
  return settings.quotation_per_km_cents === null ? 'hidden' : 'distance';
}

export function pricesByWeight(mode: RoutePricingMode): boolean {
  return mode === 'weight' || mode === 'combined';
}

export function pricesByDistance(mode: RoutePricingMode): boolean {
  return mode === 'distance' || mode === 'combined';
}

export function routePricingSummary(settings: RouteRateSettings): string {
  const mode = routePricingMode(settings);
  const terms: string[] = [];
  const weight = settings.quotation_weight_tier;
  if (pricesByWeight(mode) && weight) {
    terms.push(`${money.format(weight.base_cents / 100)} up to ${quantity.format(weight.included_grams / 1000)} kg`,
      `${money.format(weight.per_kg_cents / 100)} per extra kg`);
  }
  if (pricesByDistance(mode) && settings.quotation_per_km_cents !== null) {
    const rate = money.format(settings.quotation_per_km_cents / 100);
    const distance = settings.quotation_distance_tier;
    if (distance) {
      const included = quantity.format(distance.included_metres / 1000);
      terms.push(`${money.format(distance.base_cents / 100)} up to ${included} km`,
        `${rate} per extra km`);
    } else {
      terms.push(`${rate} per km`);
    }
  }
  return terms.join(' · ') || 'Hidden from quotes';
}

function scaledAmount(value: number | null, scale: number, minimum: number, maximum: number): number | null {
  if (value === null || !Number.isFinite(value)) return null;
  const scaled = value * scale;
  const integer = Math.round(scaled);
  return integer >= minimum && integer <= maximum && Math.abs(scaled - integer) <= 0.000001 ? integer : null;
}

export function routeWeightGrams(kg: number | null): number | null {
  return scaledAmount(kg, 1000, 1, maxRouteWeightKg * 1000);
}

export function routeRateDraft(settings?: RouteRateSettings) {
  const distance = settings?.quotation_distance_tier;
  const weight = settings?.quotation_weight_tier;
  const mode: RoutePricingMode = settings ? routePricingMode(settings) : 'weight';
  return {
    mode,
    rate: settings?.quotation_per_km_cents == null ? null : settings.quotation_per_km_cents / 100,
    includedKm: distance ? distance.included_metres / 1000 : null,
    distanceBase: distance ? distance.base_cents / 100 : null,
    includedKg: weight ? weight.included_grams / 1000 : null,
    weightBase: weight ? weight.base_cents / 100 : null,
    excessKgRate: weight ? weight.per_kg_cents / 100 : null,
  };
}

type RouteRateDraft = ReturnType<typeof routeRateDraft>;

export function routeRateSettings(draft: RouteRateDraft): Partial<RouteRateSettings> | string {
  const settings: Partial<RouteRateSettings> = { quotation_pricing_mode: draft.mode };
  if (pricesByWeight(draft.mode)) {
    const includedGrams = routeWeightGrams(draft.includedKg);
    const baseCents = scaledAmount(draft.weightBase, 100, 0, 99_999_999);
    const perKg = scaledAmount(draft.excessKgRate, 100, 0, 99_999_999);
    if (includedGrams === null || baseCents === null || perKg === null) {
      return 'Enter the included weight, starting price, and price per extra kilogram.';
    }
    settings.quotation_weight_tier = { included_grams: includedGrams, base_cents: baseCents, per_kg_cents: perKg };
  }
  if (!pricesByDistance(draft.mode)) return settings;

  const cents = scaledAmount(draft.rate, 100, 1, 99_999_999);
  if (cents === null) {
    return 'Enter a per-kilometer rate from ₱0.01 to ₱999,999.99 with up to two decimal places.';
  }

  let distance: RouteRateSettings['quotation_distance_tier'] = null;
  if (draft.mode === 'combined' || draft.includedKm !== null || draft.distanceBase !== null) {
    const includedMetres = scaledAmount(draft.includedKm, 1000, 1, 40_000_000);
    const baseCents = scaledAmount(draft.distanceBase, 100, 0, 99_999_999);
    if (includedMetres === null || baseCents === null) {
      return 'Enter both the included distance (0.001–40,000 km) and its starting charge (₱0–₱999,999.99).';
    }
    distance = { included_metres: includedMetres, base_cents: baseCents };
  }

  return { ...settings, quotation_per_km_cents: cents, quotation_distance_tier: distance };
}

export function newRouteVehicles(drafts: ReadonlyArray<{ name: string; cbm: number | null; pricing: RouteRateDraft }>): NewRouteVehicle[] | string {
  const vehicles: NewRouteVehicle[] = [];
  for (const { name: rawName, cbm, pricing } of drafts) {
    const name = rawName.trim();
    if (!name || name.length > 60) return 'Enter a name of up to 60 characters for each new vehicle type.';
    if (cbm === null || !Number.isInteger(cbm) || cbm < 1 || cbm > 200) {
      return `Enter a whole-number cargo capacity from 1 to 200 CBM for ${name}.`;
    }
    const settings = routeRateSettings(pricing);
    if (typeof settings === 'string') return `${name}. ${settings}`;
    vehicles.push({ name, cbm, quotation_per_km_cents: null, ...settings });
  }
  return vehicles;
}
