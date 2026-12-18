import { NO_ERRORS_SCHEMA, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { describe, expect, it, vi } from 'vitest';

import { PricingZone } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { Confirm } from '../../shared/confirm';
import { DistanceCard } from './distance-card';
import { PricingPage } from './pricing.page';

const zone = (id: string, code: string, base: number, step: number): PricingZone =>
  ({
    id,
    code,
    name: `Zone ${code}`,
    min_km: 1,
    max_km: 41,
    band: '1 – 40 km',
    status: 'active',
    diesel_baseline_cents: 4_300,
    notes: null,
    bracket_count: 1,
    brackets: [
      {
        id: `${id}-fleet`,
        label: 'Current fleet',
        truck_category_id: null,
        base_cents: base * 100,
        diesel_step_cents: step * 100,
        driver_salary_cents: id === 'a1' ? 82_050 : null,
        helper_salary_cents: id === 'a1' ? 140_000 : null,
        allowance_cents: id === 'a1' ? 0 : null,
        per_km_cents: 0,
        per_kg_cents: 0,
        minimum_cents: 0,
      },
    ],
  }) as unknown as PricingZone;

const ZONES = [zone('a1', 'A1', 4_165, 14), zone('g', 'G', 17_766, 98)];

function mount(sizes: unknown[] = [], categories: unknown[] = [], zones = ZONES) {
  const update = vi.fn(() => of(zones[0]));
  const customerPricingEnabled = signal(false);
  const hasPricingAccess = signal(false);
  let dieselCents = 8500;
  const recordDiesel = vi.fn((payload: { price_per_litre_cents: number }) => {
    dieselCents = payload.price_per_litre_cents;
    return of({});
  });
  TestBed.configureTestingModule({
    providers: [
      provideRouter([]),
      { provide: IdentityService, useValue: {
        customerPricingEnabled,
        has: (permission: string) => permission === 'pricing.view' && hasPricingAccess(),
      } },
      {
        provide: PricingService,
        useValue: {
          list: () => of({ data: zones }),
          update,
          recordDiesel,
          diesel: () =>
            of({
              current: { effective_on: '2026-10-10', price_per_litre_cents: dieselCents, source: null },
              baseline_cents: 4_300,
              band_floor_cents: 3_000,
              sensitivity: 0.35,
              cap_bp: 1_500,
              adjustment_bp: 0,
              capped: false,
              currency: 'PHP',
              card_cbm: 28,
              history: [],
            }),
        },
      },
      {
        provide: RateCardService,
        useValue: { truckCategories: () => of({ data: categories }), truckSizes: () => of({ data: sizes }) },
      },
      { provide: Confirm, useValue: { ask: async () => false } },
    ],
  });

  TestBed.overrideComponent(PricingPage, {
    remove: { imports: [DistanceCard] },
    add: { schemas: [NO_ERRORS_SCHEMA] },
  });

  const fixture = TestBed.createComponent(PricingPage);
  fixture.detectChanges();

  const el = fixture.nativeElement as HTMLElement;
  const rateInputs = () =>
    Array.from(el.querySelectorAll<HTMLInputElement>('tbody tr input')).map((input) => input.value);
  const open = (code: string) => {
    const button = Array.from(el.querySelectorAll<HTMLButtonElement>('li button')).find((b) =>
      b.textContent?.includes(`${code} ·`),
    );
    button?.click();
    fixture.detectChanges();
  };

  return { el, rateInputs, open, fixture, update, recordDiesel, customerPricingEnabled, hasPricingAccess };
}

describe('the rate card editor', () => {
  it('links to customer pricing when enabled and permitted', () => {
    const { el, fixture, customerPricingEnabled, hasPricingAccess } = mount();
    const link = () => el.querySelector('a[href="/customer-pricing"]');

    customerPricingEnabled.set(true);
    fixture.detectChanges();
    expect(link()).toBeNull();

    hasPricingAccess.set(true);
    fixture.detectChanges();
    expect(link()?.textContent).toContain('Customer pricing');

    customerPricingEnabled.set(false);
    fixture.detectChanges();
    expect(link()).toBeNull();
  });

  it('assigns a band to a truck class while keeping its size rates', () => {
    const { el, fixture, update } = mount([], [{ id: 'cold', name: 'Reefer', status: 'active' }]);
    const classField = el.querySelector<HTMLSelectElement>('form select[formcontrolname="truck_category_id"]')!;
    classField.value = 'cold';
    classField.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    fixture.componentInstance['save']();

    expect(update).toHaveBeenCalledWith('a1', expect.objectContaining({
      truck_category_id: 'cold',
      brackets: [expect.objectContaining({ truck_category_id: null, base_cents: 416_500 })],
    }));
  });

  it('allows choosing the same truck class before picking a different size', () => {
    const { el, fixture, update } = mount([
      { id: 'small', name: 'Small Truck', cbm: 17, status: 'active' },
      { id: 'standard', name: 'Standard Truck', cbm: 28, status: 'active' },
      { id: 'ten', name: '10 Wheeler', cbm: 54, status: 'active' },
    ], [{ id: 'dry', name: 'Dry Goods', status: 'active' }]);
    const choose = (select: HTMLSelectElement, value: string) => {
      select.value = value;
      select.dispatchEvent(new Event('change'));
      fixture.detectChanges();
    };
    const classes = () => el.querySelectorAll<HTMLSelectElement>('select[aria-label="Truck class for rate"]');
    choose(classes()[0], 'dry');

    const addRate = Array.from(el.querySelectorAll('button')).find((button) => button.textContent?.trim() === 'Add rate');
    addRate?.click();
    fixture.detectChanges();

    const selectors = el.querySelectorAll<HTMLSelectElement>('select[aria-label="Truck size for rate"]');
    expect(selectors).toHaveLength(2);
    expect(Array.from(classes()[1].options).find((option) => option.value === 'dry')?.disabled).toBe(false);
    choose(classes()[1], 'dry');
    fixture.componentInstance['save']();
    expect(update).not.toHaveBeenCalled();

    choose(selectors[1], 'ten');
    expect(selectors[1].options[0].disabled).toBe(true);
    fixture.componentInstance['save']();

    expect(update).toHaveBeenCalledWith('a1', expect.objectContaining({ brackets: [
      expect.objectContaining({ truck_category_id: 'dry', truck_size_id: null }),
      expect.objectContaining({ truck_category_id: 'dry', truck_size_id: 'ten' }),
    ] }));
  });

  it('shows the rates of the first band', () => {
    const { rateInputs } = mount();

    expect(rateInputs()).toEqual(['Current fleet', '4,165', '14', '820.5', '1,400', '0']);
  });

  it('fills the rates in again when another band is opened', () => {
    const { rateInputs, open } = mount();

    open('G');

    expect(rateInputs()).toEqual(['Current fleet', '17,766', '98', '', '', '']);
  });

  it('prints the diesel grid the way the subsidy table does', () => {
    const { el, open } = mount();

    open('G');

    const today = el.querySelector('td.font-semibold.bg-cr-tint')?.textContent ?? '';
    expect(today.replace(/[^\d]/g, '')).toBe('21882');
  });

  it('shows rates at the exact recorded diesel price using each selected zone baseline', () => {
    const { el, fixture, open, recordDiesel } = mount([], [], [
      { ...ZONES[0], diesel_baseline_cents: 8500 },
      { ...ZONES[1], diesel_baseline_cents: 8550 },
    ]);
    const price = el.querySelector<HTMLInputElement>('input[formcontrolname="price"]')!;
    price.value = '84.25';
    price.dispatchEvent(new Event('input'));
    price.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    fixture.detectChanges();

    expect(recordDiesel).toHaveBeenCalledExactlyOnceWith({ price_per_litre_cents: 8425, source: null });
    const grid = () => el.querySelector('[aria-label="Zone rates by diesel price"]')!;
    expect(grid().querySelector('th.bg-cr-tint')?.textContent).toMatch(/Today\s*84\.25/);
    expect(grid().querySelector('td.bg-cr-tint')?.textContent).toContain('4,165');

    open('G');
    expect(grid().querySelector('td.bg-cr-tint')?.textContent).toContain('17,668');
  });
});

describe('the truck sizes on the diesel grid', () => {
  it('prints a 10 wheeler as the fleet line divided by 28 and times 54', () => {
    const { el, open } = mount([
      { id: 'small', key: 'small-truck', name: 'Small Truck', cbm: 17, status: 'active' },
      { id: 'standard', key: 'standard-truck', name: 'Standard Truck', cbm: 28, status: 'active' },
      { id: 'ten', key: '10-wheeler', name: '10 Wheeler', cbm: 54, status: 'active' },
    ]);

    open('G');

    const rows = Array.from(el.querySelectorAll('tbody tr')).filter((row) =>
      row.querySelector('td.sticky'),
    );
    const ten = rows.find((row) => row.textContent?.includes('10 Wheeler · 54 cbm'));
    const today = ten?.querySelector('td.font-semibold.bg-cr-tint')?.textContent ?? '';

    expect(rows.some((row) => row.textContent?.includes('Small Truck · 17 cbm'))).toBe(true);
    expect(rows.some((row) => row.textContent?.includes('Standard Truck'))).toBe(false);
    expect(today.replace(/[^\d]/g, '')).toBe('42201');
  });
});
