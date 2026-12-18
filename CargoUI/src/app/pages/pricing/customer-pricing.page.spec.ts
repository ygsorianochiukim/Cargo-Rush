import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { BehaviorSubject, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CustomerFuelPreference, CustomerRate, CustomerRatePayload } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { PublishedPricingService } from '../../services/pricing/published-pricing.service';
import { CustomerPricingPage } from './customer-pricing.page';

it('shows the original rate card for CDI CDO and the route card for FastExpress', async () => {
  const list = vi.fn(() => of({ data: [{
    id: 'a1', code: 'A1', name: 'Original CDI band', band: '1–40 km', min_km: 1, max_km: 41,
    status: 'active', brackets: [{ id: 'fleet', label: 'Original CDI rate', base_cents: 416_500 }],
  }] }));
  const customerRates = vi.fn(() => of({ currency: 'PHP', rates: [{
    id: 'fast-route', label: 'FastExpress Butuan', amount_cents: 1_193_653, notes: null,
  }] }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true, has: () => true, customerPricingEnabled: () => true } },
    { provide: PricingService, useValue: {
      customerOptions: () => of({ data: [
        { id: 'cdi', name: 'Convenience Distribution Inc. (CDI) - CDO', contact: '' },
        { id: 'fast', name: 'FastExpress', contact: '' },
      ] }),
      customerRates,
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

  const pick = async (name: string) => {
    const search = page.querySelector<HTMLInputElement>('input[aria-label="Search customers"]')!;
    search.value = name;
    search.dispatchEvent(new Event('input'));
    await fixture.whenStable();
    page.querySelector<HTMLButtonElement>('ul[aria-label="Matching customers"] button')!.click();
    await fixture.whenStable();
  };

  await pick('CDI');
  const original = page.querySelector('app-pricing')!;
  expect(original.textContent).toContain('Original CDI band');
  expect(original.querySelector<HTMLInputElement>('input[formcontrolname="base"]')?.value).toBe('4,165');
  expect(original.querySelector('a[href="/customer-pricing"]')).toBeNull();
  expect(customerRates).not.toHaveBeenCalled();

  await pick('FastExpress');
  expect(page.querySelector('app-pricing')).toBeNull();
  expect(page.textContent).toContain('FastExpress Butuan');
  expect(customerRates).toHaveBeenCalledExactlyOnceWith('fast');
  expect(list).toHaveBeenCalledOnce();

  await pick('CDI');
  expect(page.querySelector('app-pricing')?.textContent).toContain('Original CDI band');
  expect(page.textContent).not.toContain('FastExpress Butuan');
  expect(customerRates).toHaveBeenCalledExactlyOnceWith('fast');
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
