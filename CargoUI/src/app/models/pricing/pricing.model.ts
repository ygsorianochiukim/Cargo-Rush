import type { Coordinates, GeoPoint } from '../geo/geo.model';
import { StatusValue } from '../shared/status.model';
import { Timestamped } from '../shared/envelope.model';
import type { TripType } from '../trip/trip.model';

export interface CustomerRatePayload {
  rate_card_id?: string;
  band?: {
    code: string;
    min_km: number;
    max_km: number | null;
    truck_category_id: string | null;
    truck_size_id: string | null;
  };
  label: string;
  amount_cents: number;
  notes: string | null;
  crew_rates?: PricingCrewRates;
  band_pricing?: CustomerBandPricing;
}

interface CustomerBandPricing {
  per_km_cents: number;
  per_kg_cents: number;
  minimum_cents: number;
  diesel_step_cents: number;
  diesel_baseline_cents: number;
}

export interface CustomerRate extends CustomerRatePayload {
  id: string;
  is_draft?: boolean;
  copied_band?: boolean;
  transferred_band?: boolean;
  zoned?: boolean;
  route_fuel?: {
    baseline_cents: number;
    round_trip_m: number;
    km_per_litre: number;
    origin?: string;
  };
  zone?: {
    code: string;
    name: string;
    band: string;
    min_km: number;
    max_km?: number | null;
    truck_category_id?: string | null;
    truck_size_id?: string | null;
  };
}

interface PricingCrewRates {
  driver_salary_cents: number | null;
  helper_salary_cents: number | null;
  allowance_cents: number | null;
}

export interface CustomerRateCard {
  named_cards?: { id: string; name: string; rates: CustomerRate[]; fuel_preview?: CustomerRateFuelPreview | null }[];
  demurrage_hourly_cents?: number | null;
  currency: string;
  trip_origin?: GeoPoint | null;
  can_edit_route_crew?: boolean;
  rates: CustomerRate[];
  draft_rates?: CustomerRate[];
  uses_eisenlink_default?: boolean;
  uses_company_zones?: boolean;
  fuel_preference?: CustomerFuelPreference;
  fuel_preview?: CustomerRateFuelPreview | null;
}

export interface PricingCustomer {
  id: string;
  name: string;
  contact: string;
}

export interface CustomerRateCopyResult {
  customers: number;
  added: number;
}

export interface CustomerFuelPreference {
  mode: 'live' | 'fixed' | 'none';
  price_per_litre_cents: number | null;
}

export interface CustomerRateFuelPreview {
  price_per_litre_cents: number | null;
  adjusted_base_cents: Record<string, number | undefined>;
}

export interface CustomerFuelPreferenceResult extends CustomerFuelPreference {
  fuel_preview?: CustomerRateFuelPreview | null;
}

export interface PricingBracket extends Timestamped {
  zone_id: string | null;
  id: string;
  truck_category_id: string | null;
  truck_category?: TruckCategory | null;
  truck_size_id?: string | null;
  label: string;
  min_km: number | null;
  max_km: number | null;
  range: string;
  base_cents: number;
  per_km_cents: number;
  per_kg_cents: number;
  minimum_cents: number;
  diesel_step_cents: number;
  driver_salary_cents?: number | null;
  helper_salary_cents?: number | null;
  allowance_cents?: number | null;
  position: number;
}

export interface PricingZone extends Timestamped {
  id: string;
  name: string;
  code: string;
  truck_category_id?: string | null;
  truck_category_key?: string | null;
  min_km: number;
  max_km: number | null;
  band: string;
  diesel_baseline_cents: number | null;
  position: number;
  status: StatusValue;
  notes: string | null;
  brackets: PricingBracket[];
  bracket_count: number;
}

export interface BracketPayload {
  id?: string | null;
  label: string;
  min_km?: number;
  max_km?: number | null;
  base_cents: number;
  per_km_cents?: number;
  per_kg_cents?: number;
  minimum_cents?: number;
  diesel_step_cents?: number;
  driver_salary_cents?: number | null;
  helper_salary_cents?: number | null;
  allowance_cents?: number | null;
  truck_category_id?: string | null;
  truck_size_id?: string | null;
}

export interface TruckCategory extends Timestamped {
  id: string;
  key: string;
  name: string;
  description: string | null;
  position: number;
  status: string;
  bracket_count?: number;
  vehicle_count?: number;
}

export interface TruckCategoryPayload {
  name: string;
  description?: string | null;
  position?: number;
  status?: string;
}

export interface TruckSize extends Timestamped {
  id: string;
  key: string;
  name: string;
  cbm: number;
  status: string;
  vehicle_count?: number;
}

export interface TruckSizePayload {
  name: string;
  cbm: number;
  status?: string;
}

export interface PricingZonePayload {
  name: string;
  code: string;
  truck_category_id?: string | null;
  min_km: number;
  max_km: number | null;
  diesel_baseline_cents?: number | null;
  status?: StatusValue;
  notes?: string | null;
  brackets?: BracketPayload[];
}

export function pricingZonesForClass(zones: PricingZone[], categoryId: string | null): PricingZone[] {
  const dedicated = categoryId ? zones.filter((zone) => zone.truck_category_id === categoryId) : [];
  if (dedicated.length) return dedicated;

  const general = zones.filter((zone) => !zone.truck_category_id);
  if (general.length) return general;

  return zones.filter((zone) => canPinPricingZone(zone, categoryId));
}

export function canPinPricingZone(zone: PricingZone, categoryId: string | null): boolean {
  return !zone.truck_category_id || zone.truck_category_id === categoryId
    || (zone.truck_category_key === 'dry-goods'
      && (categoryId === null || zone.brackets.some((bracket) => bracket.truck_category_id === categoryId)));
}

export interface DieselState {
  current: {
    effective_on: string;
    price_per_litre_cents: number;
    source: string | null;
  } | null;
  baseline_cents: number;
  band_floor_cents: number;
  sensitivity: number;
  cap_bp: number;
  adjustment_bp: number;
  capped: boolean;
  currency: string;
  card_cbm: number;
  history: DieselPrice[];
}

export interface DieselPrice extends Timestamped {
  id: string;
  effective_on: string;
  price_per_litre_cents: number;
  currency: string;
  source: string | null;
}

export interface DieselPricePayload {
  price_per_litre_cents: number;
  effective_on?: string;
  source?: string | null;
}

export interface ZoneAlternative {
  id: string;
  code: string;
  name: string;
  band: string;
}

export interface QuoteBreakdown {
  customer_rate_id?: string | null;
  customer_rate_label?: string | null;
  drops?: {
    count: number;
    additional_count: number;
    rate_cents: number;
    charge_cents: number | null;
  };
  cents: number | null;
  trip_rate_cents?: number | null;
  net_cents?: number | null;
  vat_cents?: number | null;
  total_cents?: number | null;
  distance_m?: number;
  distance_source?: 'manual' | QuoteRoute['distance_source'];
  card_cents: number | null;
  fuel_adjustment_bp: number;
  fuel_adjustment_cents: number;
  fuel_surcharge_cents: number;
  fuel_rule: 'step' | 'percentage' | 'route' | 'none';
  km: number;
  weight_kg: number;
  currency: string;
  source: 'zone' | 'unzoned' | 'stock_transfer' | 'customer_rate';
  needs_zone: boolean;
  reason: string | null;
  zone: { id: string; code: string; name: string; band: string } | null;
  zone_pinned: boolean;
  zone_alternatives: ZoneAlternative[];
  crew_defaults?: PricingCrewRates;
  bracket: { id: string; label: string; range: string } | null;
  volume: { cbm: number; card_cbm: number } | null;
  diesel: {
    price_per_litre_cents: number | null;
    effective_on?: string | null;
    baseline_cents: number | null;
    step_cents: number;
    pesos_above_baseline: number;
    peso_steps_from_baseline?: number;
  };
}

export interface QuoteRequest {
  customer_id?: string;
  customer_rate_id?: string;
  drop_count?: number;
  trip_type?: TripType;
  distance_km?: number;
  driving_distance_m?: number;
  origin?: Coordinates;
  destination?: Coordinates;
  weight_kg?: number;
  truck_category_id?: string | null;
  truck_size_id?: string | null;
  pricing_zone_id?: string | null;
}

export interface QuoteRoutePins {
  origin: Coordinates;
  destination: Coordinates;
}

export interface QuoteRoute {
  distance_m: number;
  distance_source: 'road' | 'driving' | 'estimate';
  path: Coordinates[];
}

export interface QuoteSettings {
  additional_drop_cents: number;
  currency?: string;
}
