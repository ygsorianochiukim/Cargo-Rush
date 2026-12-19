import { Direction, fuelTier, Lane, Mode, routeLabel, Service, SOURCES } from './rates';
import type { RoutePoint } from './road-route';

export interface QuoteDetails {
  cargo: string;
  pickupAddress: string;
  deliveryAddress: string;
  contact: string;
  validUntil: string;
  resolution: string;
}

export interface QuoteInput extends QuoteDetails {
  direction: Direction;
  quantity: number | null;
  customer: string;
  consignees: number | null;
  declaredValue: number | null;
  fuelPercent: number | null;
  pickup: boolean;
  delivery: boolean;
  returnDocs: number | null;
  handledBoxes: number | null;
  packedBoxes: number | null;
  clusterDrops: number | null;
  outerDrops: number | null;
  labor: number | null;
  approvedExtra: number | null;
  approvedExtraLabel: string;
  approvedExtraSource: string;
  fuelAnnexDiesel: number | null;
}

export interface Charge {
  label: string;
  amount: number;
  source?: string;
  basis?: string;
}

export type RoutePricingRecord = { basis: 'weight' }
  | { basis: 'distance' | 'combined'; perKmCents: number; includedMetres?: number };

export interface Estimate {
  mode: Mode;
  service: string;
  route: string;
  customer: string;
  shipment: string;
  truckName?: string;
  truckSizeId?: string;
  provisionalRates?: boolean;
  leadTime?: string;
  rateSource: string;
  lines: Charge[];
  subtotal: number;
  vat: number;
  total: number;
  notes: string[];
  details?: QuoteDetails;
  vatSource?: string;
  routeStops?: string[];
  routePins?: RoutePoint[];
  routeMetres?: number;
  routeLegMetres?: number[];
  routeSource?: 'truck' | 'driving';
  routePricing?: RoutePricingRecord;
}

export function quotationTruck(quote: Estimate): string | undefined {
  if (quote.mode !== 'truck') return undefined;
  // Older route estimates stored the truck name before the capacity and weight.
  return quote.truckName ?? (quote.service === 'Route trucking' ? quote.shipment.split(' · ')[0] : quote.service);
}

export interface SavedQuote {
  id: string;
  date: string;
  estimate: Estimate;
}

export const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
export const blankQuote: QuoteInput = {
  direction: 'outbound', quantity: null, customer: '', consignees: 1, declaredValue: null,
  fuelPercent: null, pickup: false, delivery: false, returnDocs: null, handledBoxes: null,
  packedBoxes: null, clusterDrops: null, outerDrops: null, labor: null,
  approvedExtra: null, approvedExtraLabel: '', approvedExtraSource: '', fuelAnnexDiesel: null,
  cargo: '', pickupAddress: '', deliveryAddress: '', contact: '', validUntil: '', resolution: '',
};

export function quotationFacts(estimate: Estimate): { label: string; value: string }[] {
  return [
    { label: 'Prepared for', value: estimate.customer },
    { label: 'Contact', value: estimate.details?.contact ?? '' },
    { label: 'Cargo', value: estimate.details?.cargo ?? '' },
    { label: 'Pickup address', value: estimate.details?.pickupAddress ?? '' },
    { label: 'Delivery address', value: estimate.details?.deliveryAddress ?? '' },
    { label: 'Valid until', value: estimate.details?.validUntil ?? '' },
    { label: 'Lead time', value: estimate.leadTime ?? '' },
  ].filter(({ value }) => value);
}

export function quoteDetails(input: QuoteDetails): QuoteDetails {
  return {
    cargo: input.cargo.trim(), pickupAddress: input.pickupAddress.trim(), deliveryAddress: input.deliveryAddress.trim(),
    contact: input.contact.trim(), validUntil: input.validUntil, resolution: input.resolution.trim(),
  };
}

export function resolutionRequirements(estimate: Estimate): string[] {
  return [
    ['cargo description', estimate.details?.cargo],
    ['pickup address', estimate.details?.pickupAddress],
    ['delivery address', estimate.details?.deliveryAddress],
    ['resolution statement', estimate.details?.resolution],
  ].flatMap(([label, value]) => value ? [] : [label!]);
}

const centavos = (amount: number) => Math.round(amount * 100 + 1e-7);
const totalFor = (lines: Charge[]) => lines.reduce((sum, item) => sum + centavos(item.amount), 0);

export function needsFuel(service: Service, direction: Direction): boolean {
  return service.mode === 'land' || service.mode === 'sea' || (service.mode === 'air' && direction === 'outbound');
}

export function canQuotePickup(service: Service): boolean {
  return service.mode === 'air' || (service.mode === 'sea' && service.basis === 'volume' && service.id !== 'lcl-pier');
}

export function canQuoteDelivery(service: Service, direction: Direction): boolean {
  return service.mode === 'air' ? direction === 'outbound' : canQuotePickup(service);
}

export function canQuoteReturnDocs(service: Service, direction: Direction): boolean {
  return (service.mode === 'air' && direction === 'outbound') || service.id === 'land-door';
}

export function calculateEstimate(service: Service, lane: Lane, input: QuoteInput): Estimate {
  const { direction, quantity } = input;
  if (direction === 'inbound' && !service.inbound) throw new Error('This service is published from Manila only.');
  if (service.basis !== 'trip' && (quantity === null || !Number.isFinite(quantity) || quantity <= 0 || quantity > 1_000_000)) {
    throw new Error(service.basis === 'volume' ? 'Enter a valid volume in cubic metres.' : 'Enter a valid chargeable weight in kilograms.');
  }

  const units = quantity ?? 0;
  const notes: string[] = [];
  const lines: Charge[] = [];
  const add = (label: string, amount: number, source: string, basis: string) => {
    const rounded = centavos(amount);
    if (rounded > 0) lines.push({ label, amount: rounded / 100, source, basis });
  };
  const sheet = (page: number, mode = service.mode) => `Road2Go 2026 · ${SOURCES[mode]} · p. ${page}`;
  const basePage = service.mode === 'air' && direction === 'inbound' ? 3 : lane.page;
  const feesPage = service.mode === 'air' ? basePage : service.mode === 'sea' ? (service.id === 'lcl-pier' ? 3 : 2) : service.id === 'land-branch' ? 3 : 5;
  const fuelPage = service.mode === 'air' ? 2 : feesPage;
  const vatPage = service.mode === 'truck' ? 10 : service.mode === 'air' && direction === 'outbound' ? 2 : feesPage;
  const laborPage = service.mode === 'truck' ? 8 : service.mode === 'air' ? (direction === 'inbound' ? 4 : 2)
    : service.id === 'lcl-pier' ? 4 : feesPage;
  const fees = sheet(feesPage);
  const pesos = (amount: number) => money.format(amount);

  let freight: number;
  let shipment: string;
  let freightBasis: string;
  switch (service.basis) {
    case 'weight': {
      const excess = Math.max(0, units - 5);
      const rate = units >= 1000 ? lane.bulkRate ?? lane.unitRate : lane.unitRate;
      freight = lane.minimum + excess * rate;
      freightBasis = excess ? `${pesos(lane.minimum)} minimum + ${Number(excess.toFixed(6))} kg × ${pesos(rate)}/kg` : `${pesos(lane.minimum)} minimum for the first 5 kg`;
      shipment = `${units} kg chargeable weight`;
      notes.push('The minimum covers the first 5 kg. The published excess rate applies to the remaining weight.');
      if (lane.bulkRate !== undefined && units >= 1000) notes.push('The 1-ton rate applies to excess weight for this estimate.');
      break;
    }
    case 'volume':
      freight = units <= 0.5 ? lane.minimum : units * lane.unitRate;
      freightBasis = units <= 0.5 ? `${pesos(lane.minimum)} minimum for 0.5 m³` : `${units} m³ × ${pesos(lane.unitRate)}/m³`;
      shipment = `${units} m³`;
      notes.push('The 0.5 m³ minimum applies. Larger volumes are prorated using the published 1 m³ rate.');
      break;
    case 'roro-weight':
      freight = Math.max(lane.minimum, units * lane.unitRate);
      freightBasis = `${Math.max(250, units)} kg billable × ${pesos(lane.unitRate)}/kg`;
      shipment = `${units} kg chargeable weight`;
      notes.push('RoRo by weight has a 250 kg minimum.');
      break;
    case 'trip':
      freight = lane.minimum;
      freightBasis = `1 trip × ${pesos(lane.minimum)} · ${service.label}`;
      shipment = '1 dedicated truck trip';
      break;
  }
  add('Base freight', freight, sheet(basePage), freightBasis);

  const number = (value: number | null, label: string, limit: number, integer = false): number => {
    if (value === null) return 0;
    if (!Number.isFinite(value) || value < 0 || value > limit || (integer && !Number.isInteger(value))) {
      throw new Error(`Enter a valid ${label}.`);
    }
    return value;
  };
  const count = (value: number | null, label: string) => number(value, label, 1000, true);
  const fixedFee = (label: string, quantity: number, rate: number, unit: string, source = fees) =>
    add(label, quantity * rate, source, `${quantity} × ${pesos(rate)} per ${unit}`);

  if (needsFuel(service, direction)) {
    if (input.fuelPercent === null) notes.push('Weekly temporary fuel increase (TFI) is pending and excluded from this estimate.');
    else {
      const percent = number(input.fuelPercent, 'TFI percentage', 100);
      const diesel = input.fuelAnnexDiesel;
      const annex = diesel !== null && fuelTier(service, lane, diesel) === percent;
      const source = annex ? `${sheet(5, 'sea')} · Annex A at ${pesos(diesel)}/L` : `Verified rate entered by preparer · ${sheet(fuelPage)}`;
      add(`Temporary fuel increase (${percent}%)`, freight * percent / 100, source, `${pesos(freight)} base freight × ${percent}%`);
    }
  }
  if (service.mode !== 'truck') {
    const consignees = count(input.consignees, 'number of consignees');
    if (consignees < 1) throw new Error('Enter at least one consignee.');
    fixedFee(`Waybill · ${consignees} consignee${consignees === 1 ? '' : 's'}`, consignees, 100, 'consignee');
    const declared = number(input.declaredValue, 'declared value', 1_000_000_000);
    add('Valuation (1% of declared value)', declared / 100, fees, `${pesos(declared)} declared value × 1%`);
  }
  if (canQuoteReturnDocs(service, direction)) fixedFee('Return documents', count(input.returnDocs, 'return waybill count'), 100, 'waybill');
  if (service.mode === 'land') {
    fixedFee('Handling', count(input.handledBoxes, 'handled box count'), 100, 'box');
    fixedFee('Packing', count(input.packedBoxes, 'packed box count'), 100, 'box');
  }
  if (input.pickup && canQuotePickup(service)) {
    if (service.mode === 'sea') fixedFee('Pickup', units, 1000, 'm³');
    else if (direction === 'inbound' && units <= 250) add('Provincial pullout', 2500, fees, 'Published minimum for the first 250 kg');
    else if (direction === 'outbound' && units <= 100) add('Pickup', 1000, fees, 'Published fee for the first 100 kg');
    else if (direction === 'outbound' && units >= 1000) notes.push('Outbound pickup is free from 1,000 kg.');
    else notes.push('Pickup or pullout is outside the published weight band. Confirm the fee and record it under approved extras.');
  }
  if (input.delivery && canQuoteDelivery(service, direction)) {
    if (service.mode === 'sea') fixedFee('Delivery', units, 1000, 'm³');
    else if (units <= 150) add('Delivery', 1000, fees, 'Published fee for the first 150 kg');
    else notes.push('Delivery exceeds the published first 150 kg band. Confirm the fee and record it under approved extras.');
  }
  if (service.mode === 'truck') {
    const isL300 = service.id === 'l300';
    const source = sheet(isL300 ? 8 : 9);
    fixedFee('Extra drops · within city', count(input.clusterDrops, 'within-city extra drops'), isL300 ? 450 : 750, 'drop', source);
    fixedFee('Extra drops · nearby outer city', count(input.outerDrops, 'nearby outer-city extra drops'), isL300 ? 700 : 1000, 'drop', source);
  }
  fixedFee('Labor (mano)', count(input.labor, 'labor headcount'), 1000, 'person', sheet(laborPage));
  const extra = number(input.approvedExtra, 'approved additional amount', 1_000_000_000);
  if (extra && !input.approvedExtraLabel.trim()) throw new Error('Describe the approved additional charge.');
  add(input.approvedExtraLabel.trim(), extra, input.approvedExtraSource.trim() || 'Approved amount entered by preparer', 'Fixed approved amount');

  const subtotal = totalFor(lines);
  const vat = Math.round(subtotal * 12 / 100);
  return {
    mode: service.mode, service: service.label, route: routeLabel(service, lane, direction),
    customer: input.customer.trim(), shipment,
    leadTime: service.leadTime && service.mode === 'air' && direction === 'inbound'
      ? `${service.leadTime} from flight confirmation` : service.leadTime,
    rateSource: sheet(basePage), vatSource: sheet(vatPage),
    details: quoteDetails(input),
    lines, subtotal: subtotal / 100, vat: vat / 100, total: (subtotal + vat) / 100, notes,
  };
}
