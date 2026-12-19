import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { QuotationSettingsApi } from './quotation-settings-api';
import { QuotationSettingsPage } from './quotation-settings-page';
import { RateCards } from './rate-cards';
import { TruckingChargeSettings } from './trucking-charge-settings';

it('fills sample charges only for the selected vehicle and waits for an explicit save', () => {
  const groups = [{
    title: 'Waiting time and demurrage',
    fields: [
      { id: 'hours', truck_id: 'small', label: 'Waiting allowance', unit: 'count', value: null, sample: 9 },
      { id: 'hourly', key: 'wait', truck_id: 'small', label: 'Waiting charge', unit: 'money', value: null, sample: 35000 },
      { id: 'limit', truck_id: 'small', label: 'Hourly limit', unit: 'count', value: 0, sample: 3 },
      { id: 'demurrage', truck_id: 'small', label: 'Demurrage', unit: 'percent', value: null, sample: 5000 },
      { id: 'extended', key: 'new_rate', truck_id: 'small', label: 'Extended wait', unit: 'percent', value: null, sample: 10000 },
      { id: 'other', truck_id: 'standard', label: 'Waiting charge', unit: 'money', value: null, sample: 70000 },
    ],
    terms: ['small', 'standard'].map(id => ({ truck_id: id, label: id, notation: 'Confirm rate before dispatch.' })),
  }];
  const saveTruckingCharges = vi.fn(() => of(groups));
  TestBed.configureTestingModule({ providers: [{ provide: QuotationSettingsApi, useValue: { saveTruckingCharges } }] });
  const fixture = TestBed.createComponent(TruckingChargeSettings);
  const root: HTMLElement = fixture.nativeElement;
  fixture.componentRef.setInput('groups', groups);
  fixture.detectChanges();
  const field = (id: string) => root.querySelector<HTMLInputElement>(`[name="${id}"]`)!;
  const save = root.querySelector<HTMLButtonElement>('button[type="submit"]')!;
  expect(save.disabled).toBe(true);
  expect(field('hourly').value).toBe('350');
  expect(field('demurrage').value).toBe('50');
  expect(root.querySelector('.charge-preview')?.textContent).toContain('₱350/hour');
  expect(root.querySelector('.charge-preview')?.textContent).toContain('Sample preview');
  field('extended').value = '80';
  field('extended').dispatchEvent(new Event('input'));
  fixture.detectChanges();
  expect(root.querySelector('.charge-preview')?.textContent).toContain('80% extended wait charge');
  root.querySelector<HTMLButtonElement>('.sample-actions button')!.click();
  fixture.detectChanges();
  expect(root.querySelector('.charge-preview')?.textContent).toContain('Unsaved changes');
  expect(['hours', 'hourly', 'limit', 'demurrage', 'extended', 'other'].map(id => field(id).value))
    .toEqual(['9', '350', '0', '50', '80', '700']);
  expect(saveTruckingCharges).not.toHaveBeenCalled();
  save.click();
  expect(saveTruckingCharges).toHaveBeenCalledExactlyOnceWith({ hours: 9, hourly: 35000, demurrage: 5000, extended: 8000 });
});

it('saves a single edited stop fee without adopting the remaining sample', () => {
  const groups = [{
    title: 'Extra delivery stops',
    fields: [
      { id: 'local', key: 'cluster', truck_id: 'small', label: 'Same city', unit: 'money', value: null, sample: 45000 },
      { id: 'outer', key: 'outer', truck_id: 'small', label: 'Nearby city', unit: 'money', value: null, sample: 70000 },
    ],
    terms: [{ truck_id: 'small', label: 'Small Truck', notation: 'Confirm rate before dispatch.' }],
  }];
  const saveTruckingCharges = vi.fn(() => of(groups));
  TestBed.configureTestingModule({ providers: [{ provide: QuotationSettingsApi, useValue: { saveTruckingCharges } }] });
  const fixture = TestBed.createComponent(TruckingChargeSettings);
  fixture.componentRef.setInput('groups', groups);
  fixture.detectChanges();
  const root: HTMLElement = fixture.nativeElement;
  const local = root.querySelector<HTMLInputElement>('input[name="local"]')!;
  expect(local.value).toBe('450');
  local.value = '0';
  local.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  expect(root.querySelector('.charge-preview')?.textContent).toContain('₱0 per stop');
  root.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  expect(saveTruckingCharges).toHaveBeenCalledExactlyOnceWith({ local: 0 });
});

it('refreshes additional charges when vehicles change and keeps separate vehicle drafts', async () => {
  const group = (names: string[]) => [{
    title: 'Waiting time and demurrage',
    fields: names.map((name, i) => ({ id: 'wait_' + i, truck_id: name, label: 'Waiting charge per hour', unit: 'money', value: null })),
    terms: names.map((name, i) => ({ truck_id: name, label: name, cbm: [17, 28, 54][i], notation: 'Confirm rate before dispatch.' })),
  }];
  const fleet = ['Small Truck', 'Standard Truck', '10 Wheeler'];
  const saveTruckingCharges = vi.fn(() => of(group(fleet)));
  TestBed.configureTestingModule({ providers: [{ provide: QuotationSettingsApi, useValue: { saveTruckingCharges } }] });
  const fixture = TestBed.createComponent(TruckingChargeSettings);
  const root: HTMLElement = fixture.nativeElement;
  fixture.componentRef.setInput('groups', group(fleet.slice(0, 2)));
  fixture.detectChanges();
  const input = (index: number) => root.querySelector<HTMLInputElement>(`input[name="wait_${index}"]`)!;
  input(0).value = '250.50';
  input(0).dispatchEvent(new Event('input'));
  fixture.componentRef.setInput('groups', group(fleet));
  fixture.detectChanges();
  expect([...root.querySelectorAll('.settings-vehicle-label')].map(row => row.textContent?.trim()))
    .toEqual(['Small Truck · 17 CBM', 'Standard Truck · 28 CBM', '10 Wheeler · 54 CBM']);
  expect(input(0).valueAsNumber).toBe(250.5);
  expect(input(1).value).toBe('');
  input(2).value = '0';
  input(2).dispatchEvent(new Event('input'));
  fixture.detectChanges();
  root.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  expect(saveTruckingCharges).toHaveBeenCalledExactlyOnceWith({ wait_0: 25050, wait_2: 0 });
});

it('groups published services and opens the trucking editor only after selecting Trucking', async () => {
  const settingsOptions = {
    origin: { place: 'Cargo Rush', lat: null, lng: null }, max_drop_offs: 11, truck_routing_available: false,
    trucking_charges: [{
      title: 'Mano (handling labor)',
      fields: [{ id: 'mano', label: 'Mano per head', unit: 'money', value: 100000 }],
      terms: [{ label: 'Additional mano fee', notation: 'PHP 1,000.00 per head when applicable.' }],
    }],
    truck_sizes: [{
      id: 'small', name: 'Small Truck', cbm: 17, quotation_pricing_mode: 'weight', quotation_per_km_cents: 12000,
      quotation_distance_tier: { included_metres: 15000, base_cents: 12000 },
      quotation_weight_tier: { included_grams: 15000, base_cents: 150000, per_kg_cents: 4500 },
    }],
  };
  const load = vi.fn(() => of(settingsOptions));
  const save = vi.fn(() => of({
    ...settingsOptions, truck_sizes: [{
      ...settingsOptions.truck_sizes[0], quotation_pricing_mode: 'combined',
      quotation_distance_tier: { included_metres: 15000, base_cents: 180000 },
    }],
  }));
  const saveTruckingCharges = vi.fn(() => of([{
    ...settingsOptions.trucking_charges[0],
    fields: [{ ...settingsOptions.trucking_charges[0].fields[0], value: 125050 }],
    terms: [{ label: 'Additional mano fee', notation: 'PHP 1,250.50 per head when applicable.' }],
  }]));
  TestBed.configureTestingModule({ providers: [
    provideHttpClient(), provideHttpClientTesting(),
    provideRouter([
      { path: 'settings', component: QuotationSettingsPage },
      { path: 'rate-cards', component: RateCards },
    ]),
    { provide: QuotationSettingsApi, useValue: { load, save, saveTruckingCharges } },
  ] });
  const harness = await RouterTestingHarness.create('/settings?freight=air');
  const settings = harness.routeNativeElement!;
  const category = (name: string) => [...settings.querySelectorAll<HTMLAnchorElement>('nav a')].find((link) => link.textContent?.trim() === name)!;
  expect(settings.querySelector('#published-settings-title')?.textContent).toBe('Air freight rate cards');
  expect(settings.querySelector('[aria-label="View rates for Express cargo"]')?.getAttribute('href'))
    .toBe('/rate-cards?service=express');
  expect(load).not.toHaveBeenCalled();

  category('Land freight').click();
  await harness.fixture.whenStable();
  expect(settings.querySelector('#published-settings-title')?.textContent).toBe('Land freight rate cards');
  expect(settings.querySelector('[aria-label="Start quote for Door to branch"]')?.getAttribute('href'))
    .toBe('/quotations?service=land-branch');

  category('Trucking').click();
  await harness.fixture.whenStable();
  const editor = settings.querySelector('app-quotation-rate-settings')!;
  expect(editor.closest('section')?.hidden).toBe(false);
  expect(editor.closest('section')?.querySelector('a[appTruckingRateCard]')?.getAttribute('href'))
    .toMatch(/\/api\/v1\/quotations\/trucking-rate-card\.pdf$/);
  expect(load).toHaveBeenCalledTimes(1);
  const mode = editor.querySelector<HTMLSelectElement>('select[formcontrolname="mode"]')!;
  mode.value = 'combined';
  mode.dispatchEvent(new Event('change'));
  await harness.fixture.whenStable();
  const labels = [...editor.querySelectorAll('.settings-amount-fields label')].map((label) => label.textContent?.trim());
  expect(labels).toEqual([
    'Included weight (kg)', 'Flat price for included weight (₱)', 'Price per extra kg (₱)',
    'Included distance (km)', 'Flat price for included distance (₱)', 'Price per extra km (₱)',
  ]);
  expect(editor.querySelector<HTMLInputElement>('[formcontrolname="includedKm"]')?.value).toBe('15');
  expect(editor.querySelector<HTMLInputElement>('[formcontrolname="weightBase"]')?.value).toBe('1500');
  const distanceBase = editor.querySelector<HTMLInputElement>('[formcontrolname="distanceBase"]')!;
  expect(distanceBase.value).toBe('120');
  distanceBase.value = '1800';
  distanceBase.dispatchEvent(new Event('input'));
  editor.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await harness.fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith([{
    id: 'small', quotation_pricing_mode: 'combined', quotation_distance_tier: { included_metres: 15000, base_cents: 180000 },
  }], []);
  const charges = editor.querySelector('app-trucking-charge-settings')!;
  const mano = charges.querySelector<HTMLInputElement>('input[name="mano"]')!;
  expect(mano.value).toBe('1000');
  mano.value = '1250.50';
  mano.dispatchEvent(new Event('input'));
  await harness.fixture.whenStable();
  charges.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
  await harness.fixture.whenStable();
  expect(saveTruckingCharges).toHaveBeenCalledExactlyOnceWith({ mano: 125050 });
  expect(charges.textContent).toContain('₱1,250.50 per head');

  category('Sea freight').click();
  await harness.fixture.whenStable();
  expect(editor.closest('section')?.hidden).toBe(true);
  settings.querySelector<HTMLAnchorElement>('[aria-label="View rates for RoRo · Door to door by weight"]')!.click();
  await harness.fixture.whenStable();
  expect(harness.routeNativeElement?.querySelector('h2')?.textContent).toBe('RoRo · Door to door by weight');
  const additionalCharges = harness.routeNativeElement?.querySelector('app-freight-charge-schedule');
  expect(additionalCharges?.textContent).toContain('PHP 800 per CBM');
  expect(additionalCharges?.textContent).toContain('20% of freight');
});
