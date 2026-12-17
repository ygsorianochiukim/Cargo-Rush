import { CATALOG } from './rate-catalog';
import { describe, expect, it } from 'vitest';
import { blankQuote, calculateEstimate, QuoteInput } from '../../../shared/quotations/estimate';
import { fuelTier, SERVICES } from '../../../shared/quotations/rates';

function published(serviceId: string, place: string) {
  const service = SERVICES.find(({ id }) => id === serviceId)!;
  const lane = CATALOG[serviceId].find((entry) => entry.place === place)!;
  return { service, lane };
}

function quote(serviceId: string, place: string, details: Partial<QuoteInput> = {}) {
  const { service, lane } = published(serviceId, place);
  return calculateEstimate(service, lane, { ...blankQuote, ...details });
}

describe('2026 published rate catalog', () => {
  it('contains all transcribed lane rows with unique IDs within each service', () => {
    expect(CATALOG['general']).toHaveLength(19);
    expect(CATALOG['lcl-door']).toHaveLength(16);
    expect(CATALOG['lcl-pier']).toHaveLength(16);
    expect(CATALOG['roro-kg']).toHaveLength(15);
    expect(CATALOG['land-branch']).toHaveLength(91);
    expect(CATALOG['land-door']).toHaveLength(43);
    expect(CATALOG['6w']).toHaveLength(226);
    for (const lanes of Object.values(CATALOG)) {
      expect(new Set(lanes.map((lane) => lane.id)).size).toBe(lanes.length);
      expect(lanes.every((lane) => lane.minimum > 0)).toBe(true);
    }
  });

  it('preserves wrapped locations and a distance published in metres', () => {
    expect(published('land-branch', 'San Jose Del Monte').lane.area).toBe('Bulacan');
    expect(published('land-door', 'Pasay').lane.km).toBe(0.16);
    expect(published('6w', 'Gloria/Pinamalayan Mindoro').lane.minimum).toBe(36400);
    expect(published('l300', 'Bontoc').lane.area).toBe('Mountain Province · CAR');
  });
});

describe('quotation estimates', () => {
  it('applies the air minimum, excess rate, approved fuel, fees and VAT', () => {
    const estimate = quote('general', 'Cebu', {
      quantity: 10, fuelPercent: 40, consignees: 2, declaredValue: 5000, pickup: true, returnDocs: 1,
    });
    expect(estimate.lines.find(({ label }) => label === 'Base freight')?.amount).toBe(1500);
    expect(estimate.subtotal).toBe(3450);
    expect(estimate.total).toBe(3864);
    expect(estimate.lines[0]).toMatchObject({
      source: 'Road2Go 2026 · Air Freight · 001 · p. 1',
      basis: '₱1,200.00 minimum + 5 kg × ₱60.00/kg',
    });
    expect(estimate.lines.find(({ label }) => label.startsWith('Temporary fuel'))?.source).toContain('preparer');
    expect(estimate.vatSource).toContain('p. 2');
  });

  it('records the diesel tier, manual approval reference and shipment facts as quoted', () => {
    const estimate = quote('lcl-door', 'Cebu', {
      quantity: 1.5, fuelPercent: 17, fuelAnnexDiesel: 60,
      approvedExtra: 500, approvedExtraLabel: 'Outer delivery', approvedExtraSource: 'Supplier estimate Q-21',
      cargo: '  Three boxes  ', pickupAddress: 'Manila depot', deliveryAddress: 'Cebu depot',
      resolution: 'Confirm collection at the depot.',
    });
    expect(estimate.lines.find(({ label }) => label.startsWith('Temporary fuel'))?.source).toContain('Annex A at ₱60.00/L');
    expect(estimate.lines.find(({ label }) => label === 'Outer delivery')?.source).toBe('Supplier estimate Q-21');
    expect(estimate.details).toMatchObject({
      cargo: 'Three boxes', pickupAddress: 'Manila depot', deliveryAddress: 'Cebu depot',
      resolution: 'Confirm collection at the depot.',
    });
  });

  it('uses the bulk air tier at one tonne and switches inbound route, source and lead time', () => {
    expect(quote('general', 'Laoag', { quantity: 1000 }).lines[0].amount).toBe(40500);
    const estimate = quote('express', 'Davao', { direction: 'inbound', quantity: 5, pickup: true });
    expect(estimate.route).toBe('Davao → Manila Airport');
    expect(estimate.rateSource).toMatch(/p\. 3$/);
    expect(estimate.leadTime).toContain('flight confirmation');
    expect(estimate.total).toBe(5600);
  });

  it('prices LCL with the 0.5 m³ minimum and prorates larger volumes', () => {
    expect(quote('lcl-door', 'Cebu', { quantity: 0.25 }).lines[0].amount).toBe(2650);
    expect(quote('lcl-pier', 'Cebu', { quantity: 1.5 }).lines[0].amount).toBe(6915);
    expect(() => quote('lcl-pier', 'Cebu', { quantity: 1.5, direction: 'inbound' })).toThrow('from Manila only');
  });

  it('uses the regional RoRo weight rate and 250 kg minimum', () => {
    expect(quote('roro-kg', 'Cebu', { quantity: 100 }).lines[0].amount).toBe(7500);
    expect(quote('roro-kg', 'Davao', { quantity: 300 }).lines[0].amount).toBe(12000);
  });

  it('adds land packing and handling and flags unset weekly fuel', () => {
    const estimate = quote('land-branch', 'Agoo', { quantity: 10, handledBoxes: 2, packedBoxes: 1 });
    expect(estimate.total).toBe(1288);
    expect(estimate.notes.join(' ')).toContain('TFI) is pending');
  });

  it('adds vehicle-specific extra drops and labor to trucking without a freight waybill', () => {
    const details = { clusterDrops: 2, outerDrops: 1, labor: 1 };
    expect(quote('l300', 'Makati', details).total).toBe(6832);
    expect(quote('6w', 'Makati', details).total).toBe(9744);
  });

  it('uses the correct columns of Annex A and requires confirmation outside covered tiers', () => {
    const visayas = published('lcl-door', 'Cebu');
    const mindanao = published('lcl-pier', 'Davao');
    const land = published('land-branch', 'Agoo');
    expect(fuelTier(visayas.service, visayas.lane, 59)).toBe(17);
    expect(fuelTier(mindanao.service, mindanao.lane, 76)).toBe(23);
    expect(fuelTier(land.service, land.lane, 76)).toBe(19);
    expect(fuelTier(land.service, land.lane, 216)).toBeNull();
  });

  it('rejects fractional drop counts and unlabeled approved charges', () => {
    expect(() => quote('6w', 'Makati', { clusterDrops: 1.5 })).toThrow('within-city extra drops');
    expect(() => quote('6w', 'Makati', { approvedExtra: 500 })).toThrow('Describe');
  });
});
