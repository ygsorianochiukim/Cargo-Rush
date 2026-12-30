import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { NewRouteVehicle, RouteRateChange } from '../../../../../shared/quotations/route-rate-settings';
import { routes } from '../../app.routes';
import { PayrollService } from '../../services/hr/payroll.service';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService } from '../../services/pricing/pricing.service';
import { PublishedPricingService, QuoteSource } from '../../services/pricing/published-pricing.service';
import { RouteQuotationOptions, RouteQuotationService } from '../../services/pricing/route-quotation.service';
import { ApiService } from '../../services/shared/api.service';
import { DeveloperSettingsPage } from './developer-settings.page';

it.each(['expenses.manage', 'finance.manage', ''])('shows budget categories in Fleet & Operations with permission %s', async permission => {
  const permissions = ['company.manage', permission];
  const rates = {
    trucker_commission_bp: 1200, billing_terms_days: 30, vat_registered: true,
    vat_rate_bp: 1200, withholding_rate_bp: 200, prices_include_vat: false,
  };
  const get = vi.fn((path: string) => {
    if (path === 'company') return of({ latitude: null, longitude: null, rates, rate_defaults: rates });
    if (path === 'finance/budget-categories') return of({ checking: ['Operational'], savings: ['Reserve'], cash_on_hand: ['Loans'] });
    return of([]);
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path: 'settings', component: DeveloperSettingsPage }]),
    { provide: IdentityService, useValue: { has: (key: string) => permissions.includes(key), me: () => ({ permissions }) } },
    { provide: ApiService, useValue: { get } },
  ] });
  const harness = await RouterTestingHarness.create('/settings?category=fleet-and-operations');
  const page = harness.routeNativeElement!;
  const tabs = [...page.querySelectorAll<HTMLButtonElement>('[role="tab"]')];
  const budget = tabs.find(tab => tab.textContent?.trim() === 'Budget Categories');
  expect(get).not.toHaveBeenCalledWith('finance/budget-categories');
  if (!permission) {
    expect(budget).toBeUndefined();
    return;
  }
  budget!.click();
  await harness.fixture.whenStable();
  expect(budget!.getAttribute('aria-selected')).toBe('true');
  const editor = page.querySelector('app-budget-category-editor')!;
  const accounts = [...editor.querySelectorAll('section')].map(row => [
    row.querySelector('h3')?.textContent, ...[...row.querySelectorAll('button[aria-label^="Rename "]')].map(button => button.textContent),
  ]);
  expect(accounts).toEqual([['Checking', 'Operational'], ['Cash on Hand', 'Loans'], ['Savings', 'Reserve']]);
  tabs[0].click();
  await harness.fixture.whenStable();
  expect(page.querySelector('app-budget-category-editor')).toBeNull();
  expect(tabs[0].getAttribute('aria-selected')).toBe('true');
});

it('opens one available category and preserves payroll edits when browsing other settings', async () => {
  const load = vi.fn(() => of({
    loan_max_cutoffs: 60, loan_max_amount_cents: 100_000_000, loan_rates: [],
    cash_advance_max_amount_cents: 100_000_000, apply_crew_cash_advances: false,
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path: 'settings', component: DeveloperSettingsPage }]),
    { provide: IdentityService, useValue: { has: () => false, me: () => ({ permissions: ['automation.manage'] }) } },
    { provide: PayrollService, useValue: { developerDeductionSettings: load } },
    { provide: ApiService, useValue: { get: () => of([]) } },
  ] });
  const harness = await RouterTestingHarness.create('/settings?category=portal-access');
  await harness.fixture.whenStable();
  const page = harness.routeNativeElement!;
  const openPanel = () => page.querySelector<HTMLElement>('section[aria-labelledby]:not([hidden])');

  expect(openPanel()?.querySelector('h2')?.textContent).toBe('Portal access');
  expect(openPanel()?.querySelector('app-portal-access')).toBeTruthy();
  expect(page.querySelector('option[value="cutoffs-and-benefits"]')).toBeNull();
  expect(page.querySelector('nav a[aria-current="page"]')?.textContent).toContain('Portal access');
  expect(load).not.toHaveBeenCalled();

  const picker = page.querySelector('select')!;
  picker.value = 'loans-and-advances';
  picker.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  const term = openPanel()!.querySelector<HTMLInputElement>('input[name="maxTerm"]')!;
  term.value = '18';
  term.dispatchEvent(new Event('input'));

  page.querySelector<HTMLAnchorElement>('nav a[href$="portal-access"]')!.click();
  await harness.fixture.whenStable();
  expect(TestBed.inject(Router).url).toBe('/settings?category=portal-access');
  expect(openPanel()?.querySelector('h2')?.textContent).toBe('Portal access');

  await harness.navigateByUrl('/settings?category=loans-and-advances');
  expect(openPanel()?.querySelector<HTMLInputElement>('input[name="maxTerm"]')?.value).toBe('18');
  expect(load).toHaveBeenCalledTimes(1);
});

it('saves the quote fee directly from Settings for a pricing manager', async () => {
  const save = vi.fn((settings: { additional_drop_cents: number }) => of(settings));
  const saveDefault = vi.fn((source: QuoteSource) => of({ available: true, default_source: source }));
  const options: RouteQuotationOptions = {
    origin: { place: 'CargoRush', lat: 8.5, lng: 124.59 }, max_drop_offs: 11, truck_routing_available: false,
    truck_sizes: [
      { id: 'small', name: 'Small Truck', cbm: 17, quotation_per_km_cents: 3000 },
      { id: 'large', name: '10 Wheeler', cbm: 54, quotation_per_km_cents: null },
    ],
  };
  let savedOptions = options;
  const saveRates = vi.fn((rates: RouteRateChange[], newVehicles: NewRouteVehicle[]) => {
    savedOptions = { ...savedOptions, truck_sizes: [
      ...savedOptions.truck_sizes.map((size) => ({ ...size, ...rates.find((rate) => rate.id === size.id) })),
      ...newVehicles.map((vehicle) => ({ ...vehicle, id: 'van' })),
    ] };
    return of(savedOptions);
  });
  const legacy = routes.find((route) => route.children)?.children?.find((route) => route.path === 'quotations');
  TestBed.configureTestingModule({ providers: [
    provideRouter([legacy!, { path: 'settings', component: DeveloperSettingsPage }]),
    { provide: IdentityService, useValue: {
      has: (permission: string) => permission === 'pricing.manage', me: () => ({ permissions: ['pricing.manage'] }),
    } },
    { provide: PricingService, useValue: {
      quoteSettings: () => of({ additional_drop_cents: 12500, currency: 'PHP' }), saveQuoteSettings: save,
    } },
    { provide: PublishedPricingService, useValue: {
      settings: () => of({ available: true, default_source: 'published' }), save: saveDefault,
    } },
    { provide: ApiService, useValue: { get: () => of({ services: [], rates: [] }) } },
    { provide: RouteQuotationService, useValue: { options: () => of(options), saveRates } },
  ] });
  const harness = await RouterTestingHarness.create('/quotations?tab=settings');
  const page = harness.routeNativeElement!;
  const fee = page.querySelector<HTMLInputElement>('input[formcontrolname="dropRate"]')!;
  expect(fee.value).toBe('125');
  expect(page.querySelector('app-invoice-email-settings')).toBeNull();
  fee.value = '175.5';
  fee.dispatchEvent(new Event('input'));
  fee.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith({ additional_drop_cents: 17550 });
  expect(TestBed.inject(Router).url).toBe('/settings?category=billing-and-pricing');

  const source = page.querySelector<HTMLSelectElement>('select[formcontrolname="source"]')!;
  expect(source.value).toBe('published');
  source.value = 'distance';
  source.dispatchEvent(new Event('change'));
  source.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(saveDefault).toHaveBeenCalledExactlyOnceWith('distance');

  const rates = page.querySelector('app-route-quotation-settings')!;
  const largePricing = [...rates.querySelectorAll('details')].find((details) => details.textContent?.includes('10 Wheeler'))!;
  largePricing.open = true;
  const mode = largePricing.querySelector<HTMLSelectElement>('select[formcontrolname="mode"]')!;
  mode.value = 'distance';
  mode.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  const large = largePricing.querySelector<HTMLInputElement>('input[formcontrolname="rate"]')!;
  large.value = '65.25';
  large.dispatchEvent(new Event('input'));
  const freightNav = page.querySelector('nav[aria-label="Freight categories"]')!;
  const category = (name: string) => [...freightNav.querySelectorAll('a')].find((link) => link.textContent?.trim() === name)!;
  expect([...freightNav.querySelectorAll('a')].map((link) => link.textContent?.trim())).toEqual([
    'Air freight', 'Land freight', 'Sea freight', 'Trucking',
  ]);
  category('Sea freight').click();
  await harness.fixture.whenStable();
  expect(rates.closest('[hidden]')).toBeTruthy();
  expect(page.querySelector<HTMLAnchorElement>('[aria-label="Start quote for LCL · Door to door"]')?.getAttribute('href'))
    .toBe('/quotations?pricing=published&service=lcl-door');
  expect(page.querySelector('[aria-label="Start quote for Express cargo"]')).toBeNull();
  category('Trucking').click();
  await harness.fixture.whenStable();
  expect(rates.closest('[hidden]')).toBeNull();
  expect(large.value).toBe('65.25');
  large.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(saveRates).toHaveBeenCalledExactlyOnceWith([{ id: 'large', quotation_pricing_mode: 'distance', quotation_per_km_cents: 6525 }], []);
  expect(page.textContent).toContain('Route quotation rates saved.');

  const included = largePricing.querySelector<HTMLInputElement>('input[formcontrolname="includedKm"]')!;
  const startingCharge = largePricing.querySelector<HTMLInputElement>('input[formcontrolname="distanceBase"]')!;
  included.value = '5';
  included.dispatchEvent(new Event('input'));
  startingCharge.value = '1500';
  startingCharge.dispatchEvent(new Event('input'));
  rates.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(saveRates).toHaveBeenLastCalledWith([{
    id: 'large', quotation_distance_tier: { included_metres: 5000, base_cents: 150000 },
  }], []);

  const add = [...rates.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Add vehicle type')!;
  add.click();
  await harness.fixture.whenStable();
  for (const [field, value] of Object.entries({ name: 'Cargo Van', cbm: '5', includedKg: '5', weightBase: '1500', excessKgRate: '60' })) {
    const input = rates.querySelector<HTMLInputElement>(`fieldset input[formcontrolname="${field}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }
  rates.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  expect(saveRates).toHaveBeenLastCalledWith([], [{
    name: 'Cargo Van', cbm: 5, quotation_pricing_mode: 'weight', quotation_per_km_cents: null,
    quotation_weight_tier: { included_grams: 5000, base_cents: 150000, per_kg_cents: 6000 },
  }]);
  expect(rates.textContent).toContain('₱1,500.00 up to 5 kg · ₱60.00 per extra kg');
});

it('grants one Cash Flow edit and does not renew it when saving other portal access', async () => {
  const account = {
    id: 21, name: 'Company executive', email: 'ceo@example.test', role: 'CEO',
    access: { shareholders: true, marketing: true, cash_flow_account_link: false },
    overrides: { shareholders: true, marketing: null, cash_flow_account_link: false },
  };
  const patch = vi.fn(() => of({
    ...account,
    access: { ...account.access, cash_flow_account_link: true },
    overrides: { ...account.overrides, cash_flow_account_link: true },
  }));
  const put = vi.fn(() => of({
    ...account,
    access: { ...account.access, marketing: false },
    overrides: { ...account.overrides, marketing: false, shareholder_document_companies: ['eisenlink'] },
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path: 'settings', component: DeveloperSettingsPage }]),
    { provide: IdentityService, useValue: { has: () => false, me: () => ({ permissions: ['automation.manage'] }) } },
    { provide: ApiService, useValue: { get: () => of([account]), patch, put } },
  ] });
  const harness = await RouterTestingHarness.create('/settings?category=portal-access');
  const portal = harness.routeNativeElement!.querySelector('app-portal-access')!;
  portal.querySelector<HTMLButtonElement>('li button')!.click();
  harness.detectChanges();
  await harness.fixture.whenStable();

  const field = [...portal.querySelectorAll('label')].find(item => item.textContent?.trim().startsWith('Marketing'))!;
  const select = field.querySelector('select')!;
  const coopField = [...portal.querySelectorAll('label')].find(item => item.textContent?.trim().startsWith('Coop (eMart)'))!;
  const coop = coopField.querySelector('select')!;
  coop.value = [...coop.options].find(item => item.textContent?.trim() === 'Grant access')!.value;
  coop.dispatchEvent(new Event('change', { bubbles: true }));
  select.value = [...select.options].find(item => item.textContent?.trim() === 'Remove access')!.value;
  select.dispatchEvent(new Event('change', { bubbles: true }));
  const button = (label: string) => [...portal.querySelectorAll('button')].find(item => item.textContent?.trim() === label);

  button('Enable edit again')!.click();
  expect(patch).toHaveBeenCalledExactlyOnceWith('access/portals/21', { cash_flow_account_link: true });
  expect(put).not.toHaveBeenCalled();
  harness.detectChanges();
  expect(button('Lock editing')).toBeTruthy();
  expect(portal.textContent).toContain('Cash Flow editing enabled for one save.');

  button('Documents')!.click();
  harness.detectChanges();
  const documents = portal.querySelector('#portal-access-documents')!;
  expect(documents.hasAttribute('hidden')).toBe(false);
  const companies = [...documents.querySelectorAll<HTMLInputElement>('input[type="checkbox"]')];
  expect(companies.map(option => option.checked)).toEqual([true, true]);
  companies[0].click();

  select.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  expect(put).toHaveBeenCalledExactlyOnceWith('access/portals/21', {
    shareholders: true,
    marketing: false,
    coop: true,
    shareholder_document_companies: ['eisenlink'],
  });
});
