import { HttpResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { BehaviorSubject, of } from 'rxjs';
import { beforeEach, expect, it, vi } from 'vitest';

import { CustomerFuelPreference, CustomerRate, CustomerRatePayload } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { PublishedPricingService } from '../../services/pricing/published-pricing.service';
import { CustomerPricingPage } from './customer-pricing.page';

beforeEach(() => {
  TestBed.configureTestingModule({ providers: [
    { provide: RateCardService, useValue: {
      truckCategories: () => of({ data: [{ id: 'dry', name: 'Dry goods' }] }),
      truckSizes: () => of({ data: [{ id: 'small', name: 'Small truck' }] }),
    } },
  ] });
});

it('switches between company bands and separate CDI and Safeexpress cards', async () => {
  const list = vi.fn(() => of({ data: [{
    id: 'a1', code: 'A1', name: 'Original CDI band', band: '1–40 km', min_km: 1, max_km: 41,
    status: 'active', brackets: [{ id: 'fleet', label: 'Original CDI rate', base_cents: 416_500 }],
  }] }));
  let initialized = false;
  const cdiRate: CustomerRate = { id: 'cdi-band', label: 'CDI Zone A1', amount_cents: 416_500, notes: null,
    zoned: true, transferred_band: true,
    zone: { code: 'A1', name: 'Zone A1', band: '1–40 km', min_km: 1 },
    band_pricing: { per_km_cents: 1000, per_kg_cents: 0, minimum_cents: 0, diesel_baseline_cents: 4300, diesel_step_cents: 1200 },
  };
  const cdiRateB: CustomerRate = { ...cdiRate, id: 'cdi-band-b', label: 'CDI Zone B', amount_cents: 580_000,
    zone: { code: 'B', name: 'Zone B', band: '41–80 km', min_km: 41 },
  };
  const safeRate: CustomerRate = { id: 'safe-route', label: 'Safeexpress Butuan', amount_cents: 1_193_653, notes: null };
  const customerRates = vi.fn((id: string) => of({ currency: 'PHP',
    rates: id === 'cdi' ? (initialized ? [cdiRateB, cdiRate] : []) : [safeRate], uses_company_zones: id === 'cdi' && !initialized,
    fuel_preview: id === 'cdi' ? { price_per_litre_cents: 4400, adjusted_base_cents: { 'cdi-band': 417_700 } } : null,
  }));
  const initializeCdiCard = vi.fn(() => {
    initialized = true;
    return of({ added: 2 });
  });
  const saveCustomerRate = vi.fn((_id: string, _payload: CustomerRatePayload, _rateId?: string) => of(cdiRate));
  const downloadCdiRateCard = vi.fn(() => of(new HttpResponse<Blob>()));
  const quote = vi.fn(() => of({ cents: 625_000, total_cents: 700_000, vat_cents: 75_000, currency: 'PHP' }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: ActivatedRoute, useValue: { snapshot: { data: { rateCardHome: true } }, queryParamMap: of(convertToParamMap({})) } },
    { provide: IdentityService, useValue: { can: () => true, has: () => true, customerPricingEnabled: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [
        { id: 'cdi', name: 'Convenience Distribution Inc. (CDI) - CDO', contact: '' },
        { id: 'safe', name: 'Safeexpress', contact: '' },
      ] }),
      customerRates, initializeCdiCard, saveCustomerRate, downloadCdiRateCard, quote,
      list,
      diesel: () => of({ currency: 'PHP', baseline_cents: 4300 }),
    } },
    { provide: RateCardService, useValue: {
      card: () => of({ data: [] }), truckCategories: () => of({ data: [] }), truckSizes: () => of({ data: [] }),
    } },
  ] });
  const fixture = TestBed.createComponent(CustomerPricingPage);
  const page = fixture.nativeElement as HTMLElement;
  await fixture.whenStable();

  const pick = async (id: string) => {
    const select = page.querySelector<HTMLSelectElement>('select[aria-label="Rate card"]')!;
    select.value = id;
    select.dispatchEvent(new Event('change'));
    await fixture.whenStable();
  };

  expect(page.querySelector('app-pricing')?.textContent).toContain('Original CDI band');
  await pick('cdi');
  expect(page.querySelector('app-pricing')).toBeNull();
  expect(page.textContent).toContain('CDI currently uses the company bands.');
  expect(page.querySelector('app-default-pricing')?.textContent).toContain('Original CDI band');
  [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Enable CDI band editing'))!.click();
  await fixture.whenStable();
  expect(initializeCdiCard).toHaveBeenCalledExactlyOnceWith('cdi');
  expect(page.textContent).toContain('CDI company bands');
  expect(page.querySelector('app-default-pricing')).toBeNull();
  const tableRows = [...page.querySelectorAll('app-cdi-rate-table tbody tr')];
  expect(tableRows.map((row) => row.querySelector('td')?.textContent?.trim())).toEqual(['A1', 'B']);
  expect(tableRows[0].textContent).toContain('₱4,165.00');
  expect(tableRows[0].textContent).toContain('₱4,177.00');
  tableRows[1].querySelector<HTMLButtonElement>('button[aria-label="Quote CDI Zone B"]')!.click();
  await fixture.whenStable();
  const distance = page.querySelector<HTMLInputElement>('[role="dialog"] input[formcontrolname="distance"]')!;
  distance.value = '45.5';
  distance.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  page.querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')!.click();
  await fixture.whenStable();
  expect(quote).toHaveBeenCalledExactlyOnceWith({
    customer_id: 'cdi', customer_rate_id: 'cdi-band-b', distance_km: 45.5, weight_kg: 0, drop_count: 1,
  });
  expect(page.querySelector('[role="dialog"]')?.textContent).toContain('Estimated trip total ₱7,000.00');
  page.querySelector<HTMLButtonElement>('[role="dialog"] button[aria-label="Close dialog"]')!.click();
  await fixture.whenStable();
  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Band details')!.click();
  await fixture.whenStable();

  const bands = page.querySelector('nav[aria-label="Company bands"]')!;
  const [bandA1, bandB] = Array.from(bands.querySelectorAll('button'));
  expect(bandA1.textContent).toMatch(/A1\s*1–40 km/);
  expect(bandB.textContent).toMatch(/B\s*41–80 km/);
  bandB.click();
  await fixture.whenStable();
  expect(page.querySelector('section > ul')?.textContent).toContain('CDI Zone B');
  expect(page.querySelector('section > ul')?.textContent).toContain('₱5,800.00');
  bandA1.click();
  await fixture.whenStable();
  expect(page.querySelector('dl[aria-label="Band pricing"]')?.textContent).toContain('₱10.00');
  const downloadButton = () => [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Download pricing PDF'));
  downloadButton()!.click();
  await fixture.whenStable();
  expect(downloadCdiRateCard).toHaveBeenCalledExactlyOnceWith('cdi');
  page.querySelector<HTMLButtonElement>('button[aria-label="Edit CDI Zone A1"]')!.click();
  await fixture.whenStable();
  expect(page.querySelector<HTMLInputElement>('input[formcontrolname="perKm"]')?.value).toBe('10');
  page.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await fixture.whenStable();
  expect(saveCustomerRate).toHaveBeenCalledExactlyOnceWith('cdi', expect.objectContaining({ band_pricing: cdiRate.band_pricing }), 'cdi-band');

  await pick('safe');
  expect(page.querySelector('app-cdi-rate-table')).toBeNull();
  expect(downloadButton()).toBeUndefined();
  expect(page.textContent).toContain('Safeexpress Butuan');
  expect(page.textContent).not.toContain('CDI Zone A1');
  page.querySelector<HTMLButtonElement>('button[aria-label="Edit Safeexpress Butuan"]')!.click();
  await fixture.whenStable();
  page.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await fixture.whenStable();
  expect(saveCustomerRate).toHaveBeenLastCalledWith('safe', {
    label: 'Safeexpress Butuan', amount_cents: 1_193_653, notes: null,
  }, 'safe-route');
});

it('selects a FastExpress destination and displays its rates in vehicle size order', async () => {
  const route = (id: string, label: string, amount: number, consumption: number): CustomerRate => ({
    id, label, amount_cents: amount, notes: null,
    route_fuel: { baseline_cents: 6000, round_trip_m: 404_000, km_per_litre: consumption },
  });
  const rates = [
    route('butuan-4w', 'BUTUAN · 4-wheeler', 1_193_653, 7.5),
    route('aurora-6w', 'AURORA · 6-wheeler', 1_222_378, 6),
    route('aurora-4w', 'AURORA · 4-wheeler', 948_518, 7.5),
    route('aurora-auv', 'AURORA · AUV', 786_576, 9),
    route('custom', 'Special delivery', 700_000, 7.5),
  ];
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'fast', name: 'FastExpress', contact: '' }] }),
      customerRates: () => of({
        currency: 'PHP', rates,
        fuel_preview: { price_per_litre_cents: 9000, adjusted_base_cents: { 'aurora-auv': 921_243 } },
      }),
    } },
  ] });

  const fixture = TestBed.createComponent(CustomerPricingPage);
  const page = fixture.nativeElement as HTMLElement;
  await fixture.whenStable();
  fixture.componentInstance['chooseCustomer']('fast');
  await fixture.whenStable();

  const picker = page.querySelector('nav[aria-label="Destinations"]')!;
  const pick = async (name: string) => {
    Array.from(picker.querySelectorAll('button')).find((button) => button.textContent?.includes(name))!.click();
    await fixture.whenStable();
  };
  const rateRows = () => Array.from(page.querySelectorAll('section > ul > li'));

  await pick('BUTUAN');
  expect(rateRows()).toHaveLength(1);
  expect(rateRows()[0].textContent).toContain('₱11,936.53');

  const select = page.querySelector<HTMLSelectElement>('app-field select')!;
  select.value = 'destination:aurora';
  select.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(picker.querySelector('[aria-pressed="true"]')?.textContent).toContain('AURORA');
  expect(rateRows().map((row) => row.querySelector('p')?.textContent)).toEqual(['AUV', '4-wheeler', '6-wheeler']);
  expect(rateRows()[0].textContent).toContain('₱9,212.43');
  expect(rateRows()[1].textContent).toContain('₱9,485.18');
  expect(rateRows()[2].textContent).toContain('₱12,223.78');

  await pick('Route rates');
  expect(rateRows()).toHaveLength(1);
  expect(rateRows()[0].textContent).toContain('Special delivery');
});

it('adds a customer rate and shows default pricing in its own view', async () => {
  const queryParamMap = new BehaviorSubject(convertToParamMap({}));
  const rates: CustomerRate[] = [];
  const saveRate = vi.fn((_customerId: string, payload: CustomerRatePayload) => {
    const saved = { id: 'negotiated', ...payload };
    rates.push(saved);
    return of(saved);
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: ActivatedRoute, useValue: { queryParamMap } },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'customer-1', name: 'North Retail', contact: 'Dispatch' }] }),
      customerRates: () => of({ currency: 'PHP', rates: [...rates] }),
      saveCustomerRate: saveRate,
      list: () => of({ data: [{ code: 'B1', name: 'Standard band', band: '0–50 km', brackets: [
        { id: 'standard', label: 'General', base_cents: 300_000, per_km_cents: 0, per_kg_cents: 0, minimum_cents: 0 },
      ] }] }),
      diesel: () => of({ currency: 'PHP' }),
    } },
    { provide: RateCardService, useValue: { truckCategories: () => of({ data: [] }), truckSizes: () => of({ data: [] }) } },
    { provide: PublishedPricingService, useValue: { load: () => of({
      available: true, default_source: 'published',
      catalog: { id: 'road2go-2026', label: 'Road2Go 2026', rates: {
        general: [{ id: 'cebu-visayas', place: 'Cebu', area: 'Visayas', minimum: 1200, unitRate: 60, bulkRate: 45, page: 1 }],
      } },
    }) } },
  ] });

  const fixture = TestBed.createComponent(CustomerPricingPage);
  const page = fixture.nativeElement as HTMLElement;
  const component = fixture.componentInstance;
  await fixture.whenStable();
  component['chooseCustomer']('customer-1');
  await fixture.whenStable();
  expect(page.textContent).toContain('No rates recorded for this customer');
  expect(page.textContent).not.toContain('Standard band');

  component['editRate']();
  component['form'].patchValue({ label: 'Negotiated delivery', amount: 2250.25, notes: 'Per trip' });
  component['save']();
  await fixture.whenStable();
  expect(saveRate).toHaveBeenCalledWith('customer-1', {
    label: 'Negotiated delivery', amount_cents: 225_025, notes: 'Per trip',
  }, undefined);
  expect(page.textContent).toContain('Negotiated delivery');

  queryParamMap.next(convertToParamMap({ view: 'default' }));
  await fixture.whenStable();
  expect(page.textContent).toContain('Road2Go 2026');
  expect(page.textContent).toContain('Cebu');
  expect(page.textContent).toContain('Standard band');
  expect(page.textContent).not.toContain('Negotiated delivery');
});

it('copies bands into a separate editable draft view for the recipient', async () => {
  const cdiBand: CustomerRate = { id: 'cdi-band', label: 'CDI Zone E1', amount_cents: 1_000_000, zoned: true, notes: null };
  const route: CustomerRate = { id: 'fast-route', label: 'FastExpress Butuan', amount_cents: 1_279_519, notes: null };
  const drafts: CustomerRate[] = [];
  const copy = vi.fn(() => {
    drafts.push({
      ...cdiBand, id: 'draft-band', copied_band: true, is_draft: true,
      crew_rates: { driver_salary_cents: 100_000, helper_salary_cents: 85_000, allowance_cents: 60_000 },
    });
    return of({ customers: 1, added: 1 });
  });
  const save = vi.fn((_customer: string, payload: CustomerRatePayload) => {
    drafts[0] = { ...drafts[0], ...payload };
    return of(drafts[0]);
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [
        { id: 'cdi', name: 'CDI', contact: '' }, { id: 'fast', name: 'FastExpress', contact: '' },
      ] }),
      customerRates: (id: string) => of(id === 'cdi' ? { currency: 'PHP', rates: [cdiBand] }
        : { currency: 'PHP', rates: [route], draft_rates: [...drafts] }),
      copyCustomerBands: copy,
      saveCustomerRate: save,
    } },
  ] });
  const fixture = TestBed.createComponent(CustomerPricingPage);
  const component = fixture.componentInstance;
  const page = fixture.nativeElement as HTMLElement;
  await fixture.whenStable();
  component['chooseCustomer']('cdi');
  await fixture.whenStable();
  [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Copy bands to all customers'))!.click();
  await fixture.whenStable();
  expect(copy).toHaveBeenCalledExactlyOnceWith('cdi');

  component['chooseCustomer']('fast');
  await fixture.whenStable();
  expect(page.textContent).toContain('FastExpress Butuan');
  expect(page.textContent).not.toContain('CDI Zone E1');
  [...page.querySelectorAll('button')].find((button) => button.textContent?.includes('Draft rates (1)'))!.click();
  await fixture.whenStable();
  expect(page.textContent).toContain('CDI Zone E1');
  expect(page.textContent).toContain('₱850.00');
  page.querySelector<HTMLButtonElement>('button[aria-label="Edit CDI Zone E1"]')!.click();
  component['form'].patchValue({ helper: 875 });
  component['save']();
  await fixture.whenStable();
  expect(save).toHaveBeenCalledWith('fast', expect.objectContaining({
    crew_rates: { driver_salary_cents: 100_000, helper_salary_cents: 87_500, allowance_cents: 60_000 },
  }), 'draft-band');
});

it.each([
  {
    zoned: true,
    transferred_band: true,
    zone: { code: 'A2', name: 'Zone A2', band: '1 – 40 km', min_km: 1 },
    crew_rates: { driver_salary_cents: 82_050, helper_salary_cents: 140_000, allowance_cents: 0 },
  },
  { route_fuel: { baseline_cents: 6000, round_trip_m: 322000, km_per_litre: 7.5 } },
])('shows the new diesel-adjusted price after saving the fuel preference (%j)', async (rateDetails) => {
  const customerRates = vi.fn(() => of({
    currency: 'PHP',
    fuel_preference: { mode: 'live', price_per_litre_cents: null },
    fuel_preview: { price_per_litre_cents: 8500, adjusted_base_cents: { 'a2-rate': 416700 } },
    rates: [{
      id: 'a2-rate', label: 'Contract rate', amount_cents: 416700, notes: null, ...rateDetails,
    }],
  }));
  const save = vi.fn((_customer: string, preference: CustomerFuelPreference) => of({
    ...preference, fuel_preview: { price_per_litre_cents: 10500, adjusted_base_cents: { 'a2-rate': 454700 } },
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'cdi', name: 'CDI', contact: '' }] }),
      customerRates,
      saveCustomerFuelPreference: save,
    } },
  ] });

  const fixture = TestBed.createComponent(CustomerPricingPage);
  await fixture.whenStable();
  fixture.componentInstance['chooseCustomer']('cdi');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('a[href="/pricing"]')).toBeNull();
  if (rateDetails.crew_rates) {
    expect(Array.from(page.querySelectorAll('button'), (button) => button.textContent)).not.toContain('Copy bands to all customers');
    const crew = page.querySelector('[aria-label="Crew rates"]');
    expect(crew?.textContent).toContain('₱820.50');
    expect(crew?.textContent).toContain('Per helper');
    expect(crew?.textContent).toContain('₱1,400.00');
    expect(crew?.textContent).toContain('₱0.00');
  }
  const preference = page.querySelector<HTMLElement>('[aria-label="Fuel preference"]')!;
  expect(page.textContent).toContain('Diesel ₱85.00/L');
  if (rateDetails.route_fuel) expect(page.textContent).toContain('322 km round trip · 7.5 km/L · ₱60.00/L baseline');
  expect(page.textContent).not.toContain('₱4,547.00');
  const mode = preference.querySelector<HTMLSelectElement>('select')!;
  mode.value = 'fixed';
  mode.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  const price = preference.querySelector<HTMLInputElement>('input[formcontrolname="price"]')!;
  price.value = '105';
  price.dispatchEvent(new Event('input', { bubbles: true }));
  preference.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await fixture.whenStable();

  expect(save).toHaveBeenCalledExactlyOnceWith('cdi', { mode: 'fixed', price_per_litre_cents: 10500 });
  expect(customerRates).toHaveBeenCalledOnce();
  expect(page.textContent).toContain('Fuel preference saved.');
  expect(page.textContent).toContain('Diesel ₱105.00/L');
  expect(page.textContent).toContain('₱4,547.00');
  expect(page.textContent).toContain('₱4,167.00 base · +₱380.00 fuel');
});

it('saves and reopens separate crew rates for the selected Safeexpress destination and truck', async () => {
  const route = { baseline_cents: 6000, round_trip_m: 404000, km_per_litre: 9 };
  const rates: CustomerRate[] = [
    { id: 'auv', label: 'AURORA · AUV', amount_cents: 786576, notes: null, route_fuel: route },
    { id: 'four', label: 'AURORA · 4-wheeler', amount_cents: 948518, notes: null, route_fuel: route },
  ];
  const save = vi.fn((_customer: string, payload: CustomerRatePayload, id: string) => {
    const rate = rates.find((row) => row.id === id)!;
    return of(Object.assign(rate, payload));
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'safe', name: 'Safeexpress', contact: '' }] }),
      customerRates: () => of({ currency: 'PHP', can_edit_route_crew: true, rates }),
      saveCustomerRate: save,
    } },
  ] });

  const fixture = TestBed.createComponent(CustomerPricingPage);
  await fixture.whenStable();
  fixture.componentInstance['chooseCustomer']('safe');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const edit = async (truck: string) => {
    page.querySelector<HTMLButtonElement>(`button[aria-label="Edit AURORA · ${truck}"]`)!.click();
    await fixture.whenStable();
  };
  const field = (key: string) => page.querySelector<HTMLInputElement>(`input[formcontrolname="${key}"]`)!;
  await edit('AUV');
  for (const [key, value] of Object.entries({ driver: '825.50', helper: '450', allowance: '0' })) {
    const input = field(key);
    expect(input.value).toBe('');
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }
  field('driver').form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith('safe', {
    label: 'AURORA · AUV', amount_cents: 786576, notes: null,
    crew_rates: { driver_salary_cents: 82550, helper_salary_cents: 45000, allowance_cents: 0 },
  }, 'auv');
  expect(page.querySelectorAll('[aria-label="Crew rates"]')).toHaveLength(1);
  expect(page.textContent).toContain('₱825.50');
  expect(page.textContent).not.toContain('Company crew rates by band');
  await edit('AUV');
  expect(field('helper').value).toBe('450');
  expect(field('allowance').value).toBe('0');
  await edit('4-wheeler');
  expect(field('driver').value).toBe('');
  expect(field('allowance').value).toBe('');
});

it('edits crew rates in a saved CDI rate snapshot', async () => {
  const save = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'cdi', name: 'CDI', contact: '' }] }),
      customerRates: () => of({ currency: 'PHP', rates: [{
        id: 'transferred-band', label: 'CDI short trip', amount_cents: 416700, notes: null,
        zoned: true, transferred_band: true,
        crew_rates: { driver_salary_cents: 50000, helper_salary_cents: 40000, allowance_cents: 15000 },
      }] }),
      saveCustomerRate: save,
    } },
  ] });

  const fixture = TestBed.createComponent(CustomerPricingPage);
  await fixture.whenStable();
  fixture.componentInstance['chooseCustomer']('cdi');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  page.querySelector<HTMLButtonElement>('button[aria-label="Edit CDI short trip"]')!.click();
  await fixture.whenStable();
  const helper = page.querySelector<HTMLInputElement>('input[formcontrolname="helper"]')!;
  expect(helper.value).toBe('400');
  helper.value = '450';
  helper.dispatchEvent(new Event('input', { bubbles: true }));
  helper.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  expect(save).toHaveBeenCalledWith('cdi', expect.objectContaining({
    crew_rates: { driver_salary_cents: 50000, helper_salary_cents: 45000, allowance_cents: 15000 },
  }), 'transferred-band');
});

it('saves a Safeexpress demurrage fee and displays its hourly rate', async () => {
  let fee: number | null = null;
  const save = vi.fn((_id: string, cents: number) => {
    fee = cents;
    return of({ demurrage_hourly_cents: fee });
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'safe', name: 'Safeexpress', contact: '' }] }),
      customerRates: () => of({ currency: 'PHP', demurrage_hourly_cents: fee, rates: [] }),
      saveDemurrageFee: save,
    } },
  ] });
  const fixture = TestBed.createComponent(CustomerPricingPage);
  await fixture.whenStable();
  fixture.componentInstance['chooseCustomer']('safe');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const details = page.querySelector('details')!;
  details.open = true;
  details.querySelector('input')!.value = '50';
  details.querySelector('button')!.click();
  await fixture.whenStable();
  expect(save).toHaveBeenCalledWith('safe', 5000);
  expect(page.textContent).toContain('50.00 per hour');
});

it('validates a distance band and saves it to the selected CDI card', async () => {
  const save = vi.fn((_id: string, data: CustomerRatePayload) => of({ ...data, id: 'r1' }));
  const copy = vi.fn(() => of({ added: 3 }));
  const band = { id: 'base', label: 'Default', amount_cents: 5000, notes: null, zoned: true,
    zone: { code: 'A', band: '0-40 km', min_km: 0, max_km: 40 }, band_pricing: { diesel_baseline_cents: 8200 } };
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true, has: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'cdi', name: 'CDI', contact: '' }] }),
      customerRates: () => of({ currency: 'PHP', rates: [band], named_cards: [{ id: 'cold', name: 'Cold', rates: [] }] }),
      saveCustomerRate: save, copyDefaultCdiBands: copy,
    } },
  ] });
  const fixture = TestBed.createComponent(CustomerPricingPage);
  const component = fixture.componentInstance;
  const page = fixture.nativeElement as HTMLElement;
  const button = (label: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label)!;
  component['chooseCustomer']('cdi');
  await fixture.whenStable();
  expect(button('Add band')).toBeTruthy();
  button('Add band').click();
  await fixture.whenStable();
  const code = page.querySelector<HTMLInputElement>('input[formControlName="code"]')!;
  code.value = 'A';
  code.dispatchEvent(new Event('input'));
  code.dispatchEvent(new Event('change'));
  expect(component['form'].getRawValue()).toMatchObject({ minKm: 0, maxKm: 40 });
  button('Cancel').click();
  await fixture.whenStable();
  component['chooseCard']('cold');
  await fixture.whenStable();
  button('Copy default bands').click();
  await fixture.whenStable();
  expect(copy).toHaveBeenCalledWith('cdi', 'cold');
  button('Add band').click();
  await fixture.whenStable();
  expect(page.textContent).toContain('Small truck');
  component['form'].patchValue({ code: 'r1', minKm: 10, maxKm: 5, category: 'dry', size: 'small',
    label: 'Refrigerated', amount: 5200, dieselBaseline: 82, dieselStep: 14, driver: 500 });
  component['save']();
  expect(save).not.toHaveBeenCalled();
  component['form'].patchValue({ maxKm: 40 });
  component['save']();
  await fixture.whenStable();
  expect(save).toHaveBeenCalledWith('cdi', expect.objectContaining({
    rate_card_id: 'cold', amount_cents: 520000,
    band: { code: 'R1', min_km: 10, max_km: 40, truck_category_id: 'dry', truck_size_id: 'small' },
    band_pricing: expect.objectContaining({ diesel_baseline_cents: 8200, diesel_step_cents: 1400 }),
    crew_rates: expect.objectContaining({ driver_salary_cents: 50000 }),
  }), undefined);
});

it('creates a named CDI card and saves its rate separately from the default card', async () => {
  const named: { id: string; name: string; rates: CustomerRate[] }[] = [];
  const create = vi.fn((_id: string, name: string) => {
    const card = { id: 'cold', name, rates: [] };
    named.push(card);
    return of(card);
  });
  const save = vi.fn((_id: string, data: CustomerRatePayload) => {
    const rate = { ...data, id: 'r1' };
    named[0].rates.push(rate);
    return of(rate);
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true, has: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [{ id: 'cdi', name: 'CDI', contact: '' }] }),
      customerRates: () => of({ currency: 'PHP', rates: [], named_cards: named }),
      createCustomerRateCard: create, saveCustomerRate: save,
    } },
  ] });
  const fixture = TestBed.createComponent(CustomerPricingPage);
  await fixture.whenStable();
  const component = fixture.componentInstance;
  component['chooseCustomer']('cdi');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const button = (label: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label)!;
  button('New rate card').click();
  await fixture.whenStable();
  page.querySelector<HTMLInputElement>('input[placeholder="e.g. Refrigerated"]')!.value = 'Refrigerated';
  button('Create card').click();
  await fixture.whenStable();
  expect(create).toHaveBeenCalledWith('cdi', 'Refrigerated');
  button('Add rate').click();
  await fixture.whenStable();
  component['form'].patchValue({ label: 'City delivery', amount: 4500 });
  component['save']();
  await fixture.whenStable();
  expect(save).toHaveBeenCalledWith('cdi', expect.objectContaining({ rate_card_id: 'cold', amount_cents: 450000 }), undefined);
  expect(page.textContent).toContain('City delivery');
  component['chooseCard']('');
  await fixture.whenStable();
  expect(page.textContent).not.toContain('City delivery');
});
