import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { CdkDropList } from '@angular/cdk/drag-drop';
import { provideRouter } from '@angular/router';
import { of, Subject } from 'rxjs';
import { describe, expect, it, vi } from 'vitest';

import { CustomerRateCard, PricingZone, QuoteBreakdown, QuoteRequest } from '../models/pricing/pricing.model';
import { Trip, TripPayload } from '../models/trip/trip.model';
import { CustomerService } from '../services/customer/customer.service';
import { DriverService } from '../services/driver/driver.service';
import { IdentityService } from '../services/identity/identity.service';
import { PricingService, RateCardService } from '../services/pricing/pricing.service';
import { DeliveryStoreService } from '../services/trip/delivery-store.service';
import { TripService } from '../services/trip/trip.service';
import { VehicleService } from '../services/vehicle/vehicle.service';
import { TripDialog } from './trip-dialog';
import { TripForm } from './trip-form';

describe('trip draft vehicle changes', () => {
  function mount(existing?: Trip, trips = {}, pricing?: Partial<PricingService>, renderForm = false, canManageTrips = false, canViewPricing = !!pricing, customerPricingEnabled = false) {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        { provide: TripService, useValue: { categories: () => of(['Dry goods', 'Stock transfer', 'Packaging']), ...trips } },
        {
          provide: VehicleService,
          useValue: {
            list: () =>
              of({
                data: [
                  { id: 'one', plate: 'DEMO 001', model: 'Fuso Fighter', driver_id: 'driver-one', driver_name: 'Driver One', truck_category_id: 'dry', truck_category_name: 'Dry Goods', truck_size_id: 'small', truck_size_cbm: 17 },
                  { id: 'two', plate: 'DEMO 002', model: 'Isuzu Elf', driver_id: 'driver-two', driver_name: 'Driver Two', truck_category_id: 'dry', truck_category_name: 'Dry Goods', truck_size_id: 'standard', truck_size_cbm: 28,
                    chiller_profile: { truck_size_id: 'chilled-22', truck_category_id: 'freezer' }, chiller_size_cbm: 22 },
                ],
              }),
          },
        },
        { provide: DriverService, useValue: { crew: () => of({ data: [
          { id: 'manual-driver', name: 'Marco Reyes', role: 'driver' },
        ] }) } },
        { provide: CustomerService, useValue: { list: () => of({ data: [] }) } },
        {
          provide: DeliveryStoreService,
          useValue: {
            list: () => of({ data: [
              { id: 'north', name: 'North Store', address: 'North Road' },
              { id: 'south', name: 'South Store', address: 'South Road' },
              { id: 'bugo', name: 'BUGO HIGHWAY', store_number: '4180', address: null },
            ] }),
          },
        },
        { provide: IdentityService, useValue: {
          can: (permission: string) => (canManageTrips && permission === 'trips.manage') || (canViewPricing && permission === 'pricing.view'),
          customerPricingEnabled: () => customerPricingEnabled,
        } },
        { provide: PricingService, useValue: {
          list: () => of({ data: [] }),
          quote: () => of({ cents: null } as QuoteBreakdown),
          customerRates: () => of({ currency: 'PHP', rates: [] }),
          ...pricing,
        } },
        { provide: RateCardService, useValue: { truckCategories: () => of({ data: [
          { id: 'dry', key: 'dry-goods', name: 'Dry Goods', status: 'active' },
          { id: 'freezer', key: 'freezer', name: 'Freezer / Reefer', status: 'active' },
          { id: 'other', name: 'Other type', status: 'active' },
        ] }) } },
      ],
    });

    if (!renderForm) TestBed.overrideComponent(TripForm, { set: { template: '' } });
    const fixture = TestBed.createComponent(TripForm);
    const dialog = TestBed.inject(TripDialog);
    if (existing) dialog.edit(existing);
    else dialog.create();
    fixture.detectChanges();
    return fixture;
  }

  it('preserves the draft while changing the suggested driver with the truck', () => {
    const fixture = mount();
    const component = fixture.componentInstance;
    const form = component['form'];
    component['origin'].set({ place: 'Pagadian', lat: 7.8, lng: 123.4 });
    component['destination'].set({ place: 'Ozamiz', lat: 8.1, lng: 123.8 });
    component['helpers'].set(['helper']);
    form.patchValue({
      weight_kg: 1800,
      customer_id: 'customer',
      scheduled_at: '2026-12-01T08:00',
    });

    form.controls.vehicle_id.setValue('one');
    fixture.detectChanges();
    expect(form.controls.driver_id.value).toBe('driver-one');
    form.controls.vehicle_id.setValue('two');
    fixture.detectChanges();

    expect(form.getRawValue()).toMatchObject({
      vehicle_id: 'two',
      driver_id: 'driver-two',
      origin: 'Pagadian',
      destination: 'Ozamiz',
      weight_kg: 1800,
      customer_id: 'customer',
      scheduled_at: '2026-12-01T08:00',
    });
    expect(component['helpers']()).toEqual(['helper']);
    expect(component['origin']().lat).toBe(7.8);
  });

  it('uses only company zones for a customer trip when customer pricing is paused', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const customerRates = vi.fn(() => of({ currency: 'PHP', rates: [] }));
    const quote = vi.fn((_request: QuoteRequest) => of({ cents: 400_000, currency: 'PHP' } as QuoteBreakdown));
    const zone = { id: 'zone-a', name: 'Company Zone A', band: '0–40 km', brackets: [] } as unknown as PricingZone;
    const fixture = mount(undefined, { create }, { customerRates, quote, list: () => of({ data: [zone] }) }, true, true);
    const component = fixture.componentInstance;
    component['origin'].set({ place: 'CDO', lat: null, lng: null });
    component['destination'].set({ place: 'Butuan', lat: null, lng: null });
    component['addTripCategory']('Dry goods');
    component['form'].patchValue({ vehicle_id: 'one', scheduled_at: '2026-12-01T08:00', weight_kg: 500 });
    await fixture.whenStable();

    const element = fixture.nativeElement as HTMLElement;
    const select = element.querySelector<HTMLSelectElement>('[formcontrolname="zone_id"]')!;
    select.value = 'zone-a';
    select.dispatchEvent(new Event('change'));
    component['form'].controls.customer_id.setValue('fast-express');
    fixture.detectChanges();

    await vi.waitFor(() => expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({ pricing_zone_id: 'zone-a' })));
    expect(quote.mock.lastCall?.[0]).not.toHaveProperty('customer_id');
    expect(customerRates).not.toHaveBeenCalled();
    expect(element.querySelector('[formcontrolname="customer_rate_id"]')).toBeNull();
    expect(element.querySelector('[formcontrolname="custom_price"]')).not.toBeNull();
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({ customer_id: 'fast-express', pricing_zone_id: 'zone-a' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('customer_rate_id');
  });

  it('selects rates from a named CDI card and clears the selection when returning to default rates', async () => {
    const named = { id: 'cold', name: 'Refrigerated', rates: [{ id: 'chilled', label: 'Local run', amount_cents: 450000, notes: null }] };
    const fixture = mount(undefined, {}, {
      customerRates: () => of({ currency: 'PHP', rates: [], named_cards: [named], uses_company_zones: true }),
    }, true, true, false, true);
    const component = fixture.componentInstance;
    component['form'].patchValue({ customer_id: 'cdi', vehicle_id: 'one' });
    await fixture.whenStable();
    const select = (fixture.nativeElement as HTMLElement).querySelector<HTMLSelectElement>('[aria-label="CDI rate card"]')!;
    select.value = 'cold';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(component['selectedCustomerRate']()?.id).toBe('chilled');
    expect(component['customerPricingOnly']()).toBe(true);
    select.value = '';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(component['selectedCustomerRate']()).toBeNull();
    expect(component['customerRates']()?.card?.uses_company_zones).toBe(true);
  });

  it('shows company pricing zones for CDI when its customer rate card is empty', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const zone = { id: 'zone-a', code: 'A1', name: 'Zone A1', band: '0–40 km' };
    const companyZone: PricingZone = {
      ...zone, min_km: 0, max_km: 41, diesel_baseline_cents: null, position: 0,
      status: 'active', notes: null, brackets: [], bracket_count: 0,
    };
    const quote = vi.fn((request: QuoteRequest) => of<QuoteBreakdown>({
      cents: 416_500, card_cents: 416_500, currency: 'PHP', zone, zone_pinned: !!request.pricing_zone_id,
      fuel_adjustment_bp: 0, fuel_adjustment_cents: 0, fuel_surcharge_cents: 0, fuel_rule: 'none',
      km: request.distance_km ?? 0, weight_kg: request.weight_kg ?? 0, source: 'zone', needs_zone: false,
      reason: null, zone_alternatives: [], bracket: null, volume: null,
      diesel: { price_per_litre_cents: null, baseline_cents: null, step_cents: 0, pesos_above_baseline: 0 },
    }));
    const fixture = mount(undefined, { create }, {
      customerRates: () => of({ currency: 'PHP', rates: [], uses_company_zones: true }),
      list: () => of({ data: [companyZone] }),
      quote,
    }, true, true, true, true);
    const component = fixture.componentInstance;
    const element = fixture.nativeElement as HTMLElement;
    component['origin'].set({ place: 'CDO', lat: null, lng: null });
    component['destination'].set({ place: 'Butuan', lat: null, lng: null });
    component['addTripCategory']('Dry goods');
    component['form'].patchValue({ customer_id: 'cdi', vehicle_id: 'one', scheduled_at: '2026-12-01T08:00', weight_kg: 500, km: '34' });
    await fixture.whenStable();

    expect(element.textContent).not.toContain('This customer has no active rates.');
    await vi.waitFor(() => expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      customer_id: 'cdi', distance_km: 34, pricing_zone_id: null,
    })));
    const select = element.querySelector<HTMLSelectElement>('[formcontrolname="zone_id"]')!;
    expect(Array.from(select.options, (option) => option.value)).toEqual(['', 'zone-a']);
    select.value = 'zone-a';
    select.dispatchEvent(new Event('change'));

    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({ customer_id: 'cdi', pricing_zone_id: 'zone-a' }));
      expect(element.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('₱4,165');
    });
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({ customer_id: 'cdi', pricing_zone_id: 'zone-a' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('customer_rate_id');
  });

  it.each([false, true])('shows Contis zones when selecting a customer (editing=%s)', async (editing) => {
    const rate = {
      id: 'reefer-a', label: 'Reefer Zone A · Chilled 17 CBM', amount_cents: 446400, notes: null, zoned: true,
      zone: { code: 'A', name: 'Reefer Zone A', band: '1–40 km', min_km: 1, truck_category_id: 'freezer', truck_size_id: 'small' },
    };
    const existing = editing ? {
      id: 'booked', customer_id: 'previous', vehicle_id: 'one', scheduled_at: '2026-12-01T08:00:00Z',
      status: 'scheduled', origin: 'Depot', destination: 'Store', cargo: 'Chilled', weight_kg: 500,
    } as Trip : undefined;
    const fixture = mount(existing, {}, {
      customerRates: (id) => of({ currency: 'PHP', rates: id === 'contis' ? [rate] : [] }),
    }, true, true, true, true);
    const form = fixture.componentInstance['form'];
    form.patchValue({ customer_id: 'contis', vehicle_id: 'one' });
    await fixture.whenStable();

    const element = fixture.nativeElement as HTMLElement;
    const picker = element.querySelector<HTMLSelectElement>('select[aria-label="Pricing zone"][formcontrolname="customer_rate_id"]')!;
    expect(picker.options[1].textContent).toContain(rate.label);
    expect(picker.options[1].disabled).toBe(true);
    expect(element.textContent).toContain('No zone covers this truck');

    form.controls.truck_category_id.setValue('freezer');
    await fixture.whenStable();
    expect(picker.options[1].value).toBe(rate.id);
    expect(picker.options[1].disabled).toBe(false);
    expect(element.textContent).not.toContain('No zone covers this truck');
  });

  it('supports automatic and manual customer pricing and clears the choice when the customer changes', async () => {
    const second = new Subject<CustomerRateCard>();
    const customerRates = vi.fn((id: string) => id === 'one' ? of({
      currency: 'PHP', rates: [
        { id: 'line', label: 'CDO to Butuan', amount_cents: 480_125, notes: null, zoned: true },
        {
          id: 'express', label: 'Express contract', amount_cents: 480_000, notes: null,
          route_fuel: { round_trip_m: 100_000, km_per_litre: 7.5, baseline_cents: 6000 },
        },
      ],
    }) : id === 'eisenlink' ? of({ currency: 'PHP', rates: [] }) : second);
    const quote = vi.fn((request: QuoteRequest) => of({
      cents: request.customer_rate_id === 'express' ? 520_000 : request.customer_id === 'one' ? 480_125 : 610_000,
      currency: 'PHP',
      customer_rate_id: request.customer_rate_id ?? (request.customer_id === 'one' ? 'line' : null),
      customer_rate_label: request.customer_rate_id === 'express' ? 'Express contract'
        : request.customer_id === 'one' ? 'CDO to Butuan' : 'Butuan to Davao',
      diesel: { price_per_litre_cents: request.customer_rate_id === 'express' ? 9000 : null },
      card_cents: request.customer_rate_id === 'express' ? 480_000 : null,
      fuel_surcharge_cents: request.customer_rate_id === 'express' ? 40_000 : 0,
      fuel_rule: request.customer_rate_id === 'express' ? 'route' : 'none',
      crew_defaults: { driver_salary_cents: 80_000, helper_salary_cents: 50_000, allowance_cents: 10_000 },
    } as QuoteBreakdown));
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create }, { customerRates, quote }, true, true, false, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    const element = fixture.nativeElement as HTMLElement;
    const pricing = () => element.querySelector<HTMLSelectElement>('[formcontrolname="customer_rate_id"]')!;
    const chooseExpress = () => {
      pricing().value = 'express';
      pricing().dispatchEvent(new Event('change'));
      fixture.detectChanges();
    };
    component['origin'].set({ place: 'CDO', lat: null, lng: null });
    component['destination'].set({ place: 'Butuan', lat: null, lng: null });
    component['addTripCategory']('Dry goods');
    form.patchValue({ vehicle_id: 'one', scheduled_at: '2026-12-01T08:00', weight_kg: 500 });
    form.patchValue({ zone_id: 'default-zone', custom_price: '5000' });

    form.controls.customer_id.setValue('one');
    await fixture.whenStable();
    expect(customerRates).toHaveBeenCalledWith('one');
    expect(Array.from(pricing().options, (option) => option.value)).toEqual(['', 'line', 'express']);
    expect(pricing().value).toBe('');
    expect(element.textContent).not.toContain('Company Bands pricing applies');
    expect(element.querySelector('[formcontrolname="zone_id"]')).toBeNull();
    expect(element.querySelector('[formcontrolname="custom_price"]')).toBeNull();
    expect(form.getRawValue()).toMatchObject({ zone_id: '', custom_price: '' });
    expect(form.valid).toBe(true);
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(element.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('4,801.25');
    });

    chooseExpress();
    form.controls.customer_id.setValue('two');
    await fixture.whenStable();
    expect(element.textContent).not.toContain('CDO to Butuan');
    expect(form.controls.customer_rate_id.value).toBe('');
    expect(element.querySelector('[aria-label="Trip rate preview"]')).toBeNull();
    component['submit']();
    expect(create).not.toHaveBeenCalled();
    second.next({ currency: 'PHP', rates: [] });
    await fixture.whenStable();
    expect(element.textContent).toContain('This customer has no active rates.');
    expect(element.querySelector('[formcontrolname="zone_id"]')).toBeNull();
    expect(component['needsCustomerRate']()).toBe(true);
    second.next({ currency: 'PHP', rates: [{ id: 'other-line', label: 'Butuan to Davao', amount_cents: 610_000, notes: null }] });
    await fixture.whenStable();
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(element.textContent).toContain('Butuan to Davao');
    });
    expect(Array.from(pricing().options, (option) => option.value)).toEqual(['', 'other-line']);
    expect(element.textContent).not.toContain('CDO to Butuan');

    form.controls.customer_id.setValue('eisenlink');
    await fixture.whenStable();
    expect(element.textContent).toContain('This customer has no active rates.');
    expect(element.querySelector('[formcontrolname="zone_id"]')).toBeNull();
    expect(quote).not.toHaveBeenCalledWith(expect.objectContaining({ customer_id: 'eisenlink' }));

    form.controls.customer_id.setValue('one');
    await fixture.whenStable();
    chooseExpress();
    form.controls.driver_id.setValue('driver-two');
    component['helpers'].set(['helper-one', 'helper-two']);
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({ customer_id: 'one', customer_rate_id: 'express' }));
      expect(element.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('5,200.00');
      expect(element.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('₱4,800.00 base + ₱400.00 fuel');
      expect(component['crewDefaults']()).toEqual({
        driver_salary_cents: 80_000, helper_salary_cents: 100_000, allowance_cents: 10_000,
      });
      expect(element.textContent).toContain('₱500.00 per helper from the card.');
    });
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({ customer_id: 'one', customer_rate_id: 'express' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('price_cents');
  });

  it('previews an imported customer band using the trip distance and weight', async () => {
    const quote = vi.fn((request: QuoteRequest) => of({
      cents: request.customer_id === 'cdi' ? 579_500 : 300_000, currency: 'PHP',
      customer_rate_id: 'zone-line',
      customer_rate_label: 'A1',
      diesel: { price_per_litre_cents: 8000 },
      crew_defaults: { driver_salary_cents: 100_000, helper_salary_cents: 85_000, allowance_cents: 60_000 },
    } as QuoteBreakdown));
    const fixture = mount(undefined, {}, {
      quote,
      customerRates: () => of({ currency: 'PHP', rates: [
        {
          id: 'zone-line', label: 'A1 · Small Truck', amount_cents: 416_500, notes: null, zoned: true,
          zone: { code: 'A1', name: 'Zone A1', band: '0–40 km', min_km: 0, truck_category_id: 'dry', truck_size_id: 'small' },
        },
        {
          id: 'larger-truck', label: 'A1 · Standard Truck', amount_cents: 516_500, notes: null, zoned: true,
          zone: { code: 'A1', name: 'Zone A1', band: '0–40 km', min_km: 0, truck_category_id: 'dry', truck_size_id: 'standard' },
        },
      ] }),
    }, true, true, true, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    form.patchValue({ customer_id: 'cdi', vehicle_id: 'one', weight_kg: 500, km: '34' });
    form.controls.km.markAsDirty();
    await fixture.whenStable();

    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
        customer_id: 'cdi', distance_km: 34, weight_kg: 500,
      }));
      expect(fixture.nativeElement.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('₱5,795.00');
      expect(fixture.nativeElement.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('Diesel ₱80.00/L');
      expect(fixture.nativeElement.textContent).toContain('₱850.00 per helper from the card.');
    });
    const element = fixture.nativeElement as HTMLElement;
    const zones = element.querySelector<HTMLSelectElement>('[formcontrolname="customer_rate_id"]')!;
    expect(Array.from(zones.options, (option) => option.value)).toEqual(['', 'zone-line']);
    expect(element.querySelector('[formcontrolname="zone_id"]')).toBeNull();
    expect(element.querySelector('[placeholder="Search covered destinations"]')).toBeNull();
  });

  it('books covered Safeexpress cities from N&G Industrial without delivery stores from another customer', async () => {
    const trip_origin = { place: 'N&G Industrial', lat: 8.47596, lng: 124.72260 };
    const route_fuel = { origin: 'Cagayan Warehouse', round_trip_m: 21_800, km_per_litre: 7.5, baseline_cents: 6000 };
    const quote = vi.fn((request: QuoteRequest) => of({
      cents: 320_000, currency: 'PHP', customer_rate_id: request.customer_rate_id, diesel: { price_per_litre_cents: 8000 },
    } as QuoteBreakdown));
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create }, {
      quote, customerRates: (id) => of(id === 'safeexpress' ? { currency: 'PHP', trip_origin, rates: [
        { id: 'city-four', label: 'CAGAYAN · 4-wheeler', amount_cents: 320_000, notes: null, route_fuel },
        { id: 'city-six', label: 'CAGAYAN · 6-wheeler', amount_cents: 420_000, notes: null, route_fuel },
        { id: 'butuan', label: 'BUTUAN · 4-wheeler', amount_cents: 850_000, notes: null, route_fuel },
        { id: 'copied-zone', label: 'Zone A1', amount_cents: 416_500, notes: null, zoned: true, copied_band: true },
      ] } : { currency: 'PHP', rates: [], uses_company_zones: true }),
    }, true, true, true, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    const element = fixture.nativeElement as HTMLElement;
    component['origin'].set({ place: 'Depot', lat: null, lng: null });
    component['destination'].set({ place: 'Gaisano City Mall', lat: 8.48636, lng: 124.64988 });
    component['addTripCategory']('Dry goods');
    form.patchValue({ customer_id: 'safeexpress', vehicle_id: 'one', scheduled_at: '2026-12-01T08:00', weight_kg: 500 });
    await fixture.whenStable();
    expect(form.controls.origin.value).toBe('N&G Industrial');
    expect(form.controls.destination.value).toBe('');
    expect(element.querySelector('app-location-field')).toBeNull();
    expect(element.textContent).not.toContain('Rate destination');
    expect(element.textContent).not.toContain('Delivery stores (optional)');
    expect(element.querySelector('[placeholder="Search by store number or name"]')).toBeNull();
    expect(component['needsCustomerRate']()).toBe(true);
    const chooseCity = async (city: string) => {
      const cities = element.querySelector<HTMLSelectElement>('select[aria-label="Destination"]')!;
      expect(Array.from(cities.options, (option) => option.value)).toEqual(['', 'butuan', 'cagayan']);
      cities.value = city;
      cities.dispatchEvent(new Event('change'));
      await fixture.whenStable();
    };
    await chooseCity('butuan');
    expect(form.controls.customer_rate_id.value).toBe('butuan');
    form.controls.customer_id.setValue('cdi');
    await fixture.whenStable();
    expect(form.controls.origin.value).toBe('Depot');
    expect(form.controls.destination.value).toBe('Gaisano City Mall');
    expect(element.querySelectorAll('app-location-field')).toHaveLength(2);
    expect(element.textContent).toContain('Delivery stores (optional)');
    component['addStop']('north');
    component['addStop']('south');
    expect(component['analysisDraft']().store_ids).toEqual(['north', 'south']);
    form.controls.customer_id.setValue('safeexpress');
    await fixture.whenStable();
    expect(element.textContent).not.toContain('Delivery stores (optional)');
    expect(element.textContent).not.toContain('include the full route through all stops');
    expect(component['analysisDraft']().store_ids).toEqual([]);
    expect(component['selectedRateDestination']()).toBeUndefined();
    await chooseCity('butuan');
    await chooseCity('cagayan');
    expect(form.controls.customer_rate_id.value).toBe('');
    expect(form.controls.destination.value).toBe('CAGAYAN');
    expect(element.textContent).toContain('N&G Industrial → CAGAYAN');
    const trucks = element.querySelector<HTMLSelectElement>('[aria-label="Truck for this rate"]')!;
    expect(Array.from(trucks.options, (option) => option.value)).toEqual(['', 'city-four', 'city-six']);
    trucks.value = 'city-four';
    trucks.dispatchEvent(new Event('change'));
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
        customer_id: 'safeexpress', customer_rate_id: 'city-four',
      }));
    });
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      customer_id: 'safeexpress', customer_rate_id: 'city-four', origin: 'N&G Industrial',
      origin_lat: 8.47596, origin_lng: 124.72260, destination: 'CAGAYAN',
      destination_lat: null, destination_lng: null,
    }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('store_ids');
  });

  it('keeps the separate destination picker for route cards without a fixed origin', async () => {
    const routeFuel = { origin: 'Cagayan Warehouse', round_trip_m: 322_000, km_per_litre: 7.5, baseline_cents: 6000 };
    const quote = vi.fn((request: QuoteRequest) => of({
      cents: 1_279_519, customer_rate_id: request.customer_rate_id, customer_rate_label: 'BUTUAN · 4-wheeler',
      currency: 'PHP', diesel: { price_per_litre_cents: 8000 }, fuel_rule: 'route',
      card_cents: 1_193_653, fuel_surcharge_cents: 85_866,
    } as QuoteBreakdown));
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create }, {
      quote,
      customerRates: () => of({ currency: 'PHP', rates: [
        { id: 'butuan-four', label: 'BUTUAN · 4-wheeler', amount_cents: 1_193_653, notes: null, route_fuel: routeFuel },
        { id: 'butuan-six', label: 'BUTUAN · 6-wheeler', amount_cents: 1_300_000, notes: null, route_fuel: routeFuel },
        { id: 'surigao-four', label: 'SURIGAO · 4-wheeler', amount_cents: 1_400_000, notes: null, route_fuel: routeFuel },
        { id: 'copied-zone', label: 'Zone A1', amount_cents: 416_500, notes: null, zoned: true, copied_band: true },
      ] }),
    }, true, true, true, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    const element = fixture.nativeElement as HTMLElement;
    component['addTripCategory']('Dry goods');
    form.patchValue({ customer_id: 'route-customer', vehicle_id: 'one', weight_kg: 500, scheduled_at: '2026-12-01T08:00' });
    await fixture.whenStable();

    const search = element.querySelector<HTMLInputElement>('input[placeholder="Search covered destinations"]')!;
    const trucks = element.querySelector<HTMLSelectElement>('[aria-label="Truck for this rate"]')!;
    expect(element.querySelector('[formcontrolname="zone_id"]')).toBeNull();
    expect(element.querySelector('[formcontrolname="truck_category_id"]')).toBeNull();
    expect(Array.from(trucks.options, (option) => option.value)).toEqual(['']);
    expect(component['routeDestinations']().map((destination) => destination.label)).toEqual(['BUTUAN', 'SURIGAO']);
    search.value = 'butuan';
    search.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    const destination = element.querySelector<HTMLButtonElement>('[aria-label="Covered destinations"] button')!;
    expect(destination.textContent?.trim()).toBe('BUTUAN');
    destination.click();
    fixture.detectChanges();
    expect(component['destination']().place).toBe('BUTUAN');
    expect(component['origin']().place).toBe('Cagayan Warehouse');
    expect(element.textContent).toContain('161 km one way');
    expect(Array.from(trucks.options, (option) => option.value)).toEqual(['', 'butuan-four', 'butuan-six']);
    expect(component['needsCustomerRate']()).toBe(true);

    trucks.value = 'butuan-four';
    trucks.dispatchEvent(new Event('change'));
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
        customer_id: 'route-customer', customer_rate_id: 'butuan-four', pricing_zone_id: null,
      }));
      expect(element.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('₱12,795.19');
      expect(element.textContent).toContain('Pricing may change during the trip');
      expect(element.textContent).toContain('waiting time or demurrage');
    });
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      customer_id: 'route-customer', customer_rate_id: 'butuan-four', origin: 'Cagayan Warehouse', destination: 'BUTUAN',
    }));
  });

  it('switches from the dry rate card to reefer and submits the selected class as a dispatcher', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const dryZone = { id: 'dry-a', name: 'Dry Zone A', band: '1–40 km', truck_category_id: 'dry', brackets: [] } as unknown as PricingZone;
    const reeferZone = { id: 'reefer-a', name: 'Reefer Zone A', band: '1–40 km', truck_category_id: 'freezer', brackets: [] } as unknown as PricingZone;
    const quote = vi.fn((request: QuoteRequest) => of({
      cents: request.truck_category_id === 'freezer' ? 446_400 : 600_000, currency: 'PHP', km: 18,
    } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, {
      list: () => of({ data: [dryZone, reeferZone] }), quote,
    }, true, true, false);
    const component = fixture.componentInstance;
    component['origin'].set({ place: 'Depot', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    component['form'].patchValue({ vehicle_id: 'one', weight_kg: 1000, km: '18', scheduled_at: '2026-12-01T08:00' });
    component['form'].controls.km.markAsDirty();
    component['addTripCategory']('Dry goods');
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    const category = el.querySelector<HTMLSelectElement>('[formcontrolname="truck_category_id"]')!;
    const zone = el.querySelector<HTMLSelectElement>('[formcontrolname="zone_id"]')!;
    const select = (element: HTMLSelectElement, value: string) => {
      element.value = value;
      element.dispatchEvent(new Event('change'));
      fixture.detectChanges();
    };

    await vi.waitFor(() => {
      fixture.detectChanges();
      expect([...zone.options].map((option) => option.value)).toEqual(['', 'dry-a']);
    });
    select(zone, 'dry-a');
    select(category, 'freezer');
    expect([...zone.options].map((option) => option.value)).toEqual(['', 'reefer-a']);
    expect(zone.value).toBe('');
    select(zone, 'reefer-a');

    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(el.querySelector('[aria-label="Trip rate preview"]')?.textContent).toContain('4,464');
    });
    expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      truck_category_id: 'freezer', truck_size_id: 'small', distance_km: 18, pricing_zone_id: 'reefer-a',
    }));
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      truck_category_id: 'freezer', pricing_zone_id: 'reefer-a', distance_total_m: 18_000,
    }));
  });

  it('searches by plate, model, and driver name and keeps the manual driver when the truck changes', () => {
    const fixture = mount(undefined, {}, undefined, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    const el = fixture.nativeElement as HTMLElement;
    const find = (placeholder: string, query: string) => {
      const input = el.querySelector<HTMLInputElement>(`input[placeholder="${placeholder}"]`)!;
      input.value = query;
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();
      return input;
    };
    const click = (text: string) => {
      const button = Array.from(el.querySelectorAll('button')).find((option) => option.textContent?.trim() === text)!;
      button.click();
      fixture.detectChanges();
    };

    find('Search by plate or model', '001 fuso').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    fixture.detectChanges();
    expect(form.controls.vehicle_id.value).toBe('one');
    expect(form.controls.driver_id.value).toBe('driver-one');

    click('Swap driver for this trip');
    find('Search by driver name', 'reyes');
    click('Marco Reyes');
    find('Search by plate or model', 'isuzu');
    click('DEMO 002 — Isuzu Elf');

    expect(form.controls.vehicle_id.value).toBe('two');
    expect(form.controls.driver_id.value).toBe('manual-driver');
    expect(component['swapping']()).toBe(true);
  });

  it('shows the selected size and previews the matching rate when the truck changes', async () => {
    const quote = vi.fn((request: { truck_size_id?: string | null }) => of({
      cents: request.truck_size_id === 'small' ? 523_000 : 620_100,
    } as QuoteBreakdown));
    const fixture = mount(undefined, {}, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    form.patchValue({ zone_id: 'zone-b', vehicle_id: 'one' });
    fixture.detectChanges();

    expect(component['vehiclePricingHint']()).toBe('17 CBM · Dry Goods');
    await vi.waitFor(() => expect(component['currentPreview']()?.cents).toBe(523_000));
    expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      pricing_zone_id: 'zone-b', truck_category_id: 'dry', truck_size_id: 'small',
    }));

    form.controls.vehicle_id.setValue('two');
    fixture.detectChanges();
    expect(component['vehiclePricingHint']()).toBe('28 CBM · Dry Goods');
    expect(component['currentPreview']()).toBeNull();
    await vi.waitFor(() => expect(component['currentPreview']()?.cents).toBe(620_100));
    expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      pricing_zone_id: 'zone-b', truck_category_id: 'dry', truck_size_id: 'standard',
    }));
    form.controls.customer_id.setValue('contis');
    expect(component['vehiclePricingHint']()).toBe('28 CBM · Dry Goods');
    form.controls.truck_category_id.setValue('freezer');
    fixture.detectChanges();
    expect(component['vehiclePricingHint']()).toBe('22 CBM · Freezer / Reefer');
    await vi.waitFor(() => expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      truck_category_id: 'freezer', truck_size_id: 'chilled-22',
    })));
    form.controls.customer_id.setValue('cdi');
    expect(component['vehiclePricingHint']()).toBe('22 CBM · Freezer / Reefer');
    form.controls.truck_category_id.setValue('dry');
    fixture.detectChanges();
    expect(component['vehiclePricingHint']()).toBe('28 CBM · Dry Goods');
  });

  it('shows and saves the rate for the selected truck class on the trip', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const quote = vi.fn((request: { truck_category_id?: string | null }) => of({
      cents: request.truck_category_id === 'other' ? 740_000 : 523_000,
      currency: 'PHP',
      km: 30,
    } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, { list: () => of({ data: [] }), quote }, true);
    const component = fixture.componentInstance;
    component['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    component['form'].patchValue({ vehicle_id: 'one', weight_kg: 500, km: '30', scheduled_at: '2026-12-01T08:00' });
    component['addTripCategory']('Dry goods');
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    const picker = el.querySelector<HTMLSelectElement>('[aria-label="Class of truck"]')!;
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect([...picker.options].some((option) => option.value === 'other')).toBe(true);
      expect(component['currentPreview']()?.cents).toBe(523_000);
    });
    picker.value = 'other';
    picker.dispatchEvent(new Event('change'));
    expect(component['currentPreview']()).toBeNull();

    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(el.textContent).toContain('Other type rate');
      expect(el.textContent).toContain('7,400');
    });
    expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({
      truck_category_id: 'other', truck_size_id: 'small', distance_km: 30,
    }));

    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({ vehicle_id: 'one', truck_category_id: 'other' }));
  });

  it('shows projected fuel and saves the inputs with the trip', () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create }, undefined, true, true);
    const component = fixture.componentInstance;
    component['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    component['form'].patchValue({ vehicle_id: 'two', weight_kg: 500, scheduled_at: '2026-12-01T08:00' });
    component['addTripCategory']('Dry goods');
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    for (const [name, value] of [['km', '120'], ['fuel_price', '89'], ['fuel_efficiency', '4']]) {
      const input = el.querySelector<HTMLInputElement>(`[formcontrolname="${name}"]`)!;
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    fixture.detectChanges();

    const projection = el.querySelector('[aria-label="Fuel projection"]')?.textContent;
    expect(projection).toContain('120 km at 4 km/L');
    expect(projection).toContain('30 L');
    expect(projection).toContain('₱2,670.00');
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      distance_total_m: 120_000, projected_fuel_price_cents: 8900, projected_km_per_litre: 4,
    }));
  });

  it('skips the driver rate for the designated driver and keeps helper and allowance defaults', async () => {
    const quote = vi.fn(() => of({
      cents: 523_000,
      crew_defaults: { driver_salary_cents: 80_000, helper_salary_cents: 140_000, allowance_cents: 50_000 },
    } as QuoteBreakdown));
    const fixture = mount(undefined, {}, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    form.controls.vehicle_id.setValue('one');
    component['helpers'].set(['helper']);
    fixture.detectChanges();

    await vi.waitFor(() => expect(component['crewDefaults']()).toEqual({
      driver_salary_cents: null, helper_salary_cents: 140_000, allowance_cents: 50_000,
    }));

    component['helpers'].set(['helper', 'second-helper']);
    expect(component['crewDefaults']()?.helper_salary_cents).toBe(280_000);

    form.controls.driver_id.setValue('driver-two');
    expect(component['crewDefaults']()?.driver_salary_cents).toBe(80_000);
  });

  it.each([['A', 'B'], ['D', 'D']])('previews %s plus %s and clears the second charge with the remarks', async (primary, additional) => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const zones = ['A', 'B', 'D'].map((id, position): PricingZone => ({
      id, code: id, name: 'Zone ' + id, band: id, status: 'active', brackets: [],
      position, min_km: position * 40, max_km: (position + 1) * 40,
      diesel_baseline_cents: null, bracket_count: 0, notes: null,
    }));
    const fixture = mount(undefined, { create }, {
      list: () => of({ data: zones }),
      quote: (request: QuoteRequest) => of({
        cents: request.pricing_zone_id === 'B' ? 523_000 : 416_500, currency: 'PHP',
        zone: zones.find(z => z.id === request.pricing_zone_id) ?? null, zone_pinned: true,
        card_cents: request.pricing_zone_id === 'B' ? 523_000 : 416_500,
        crew_defaults: { driver_salary_cents: 10000, helper_salary_cents: 5000, allowance_cents: 2000 },
        fuel_adjustment_bp: 0, fuel_adjustment_cents: 0, fuel_surcharge_cents: 0, fuel_rule: 'none',
        km: 0, weight_kg: 500, source: 'zone', needs_zone: false,
        reason: null, zone_alternatives: [], bracket: null, volume: null,
        diesel: { price_per_litre_cents: null, baseline_cents: null, step_cents: 0, pesos_above_baseline: 0 },
      } satisfies QuoteBreakdown),
    }, true, true);
    const component = fixture.componentInstance;
    const form = component['form'];
    component['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    component['addTripCategory']('Dry goods');
    form.patchValue({ weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one', zone_id: primary });
    form.controls.zone_id.markAsDirty();
    form.controls.driver_id.setValue('manual-driver');
    component['helpers'].set(['helper', 'second-helper']);
    await fixture.whenStable();
    const page = fixture.nativeElement as HTMLElement;
    const notes = page.querySelector<HTMLTextAreaElement>('textarea[formControlName="notes"]')!;
    const extra = page.querySelector<HTMLSelectElement>('select[formControlName="additional_zone_id"]')!;
    expect(extra.closest('fieldset')?.disabled).toBe(true);
    notes.value = 'Extra stop';
    notes.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    expect(extra.closest('fieldset')?.disabled).toBe(false);
    expect(extra.querySelector<HTMLOptionElement>(`option[value="${primary}"]`)?.disabled).toBe(primary !== 'D');
    extra.value = additional;
    extra.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(component['additionalZoneBlocked']()).toBe(true);
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(page.textContent).toContain('Trip total');
      expect(component['additionalZoneBlocked']()).toBe(false);
    }, { timeout: 3000 });
    expect(component['crewDefaults']()).toEqual({
      driver_salary_cents: 20000, helper_salary_cents: 20000, allowance_cents: 4000,
    });
    form.controls.notes.setValue(' ');
    expect(component['crewDefaults']()?.helper_salary_cents).toBe(10000);
    expect(component['crewDefaults']()?.allowance_cents).toBe(2000);
    expect(form.controls.additional_zone_id.value).toBe('');
    form.controls.notes.setValue('  Use north gate  ');
    component['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      notes: 'Use north gate', pricing_zone_id: primary, additional_zone_id: null,
    }));
  });

  it('previews and saves a selected zone with kilometers left blank', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const quote = vi.fn(() => of({ cents: 523_000 } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    component['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    form.patchValue({ weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one' });
    component['addTripCategory']('Dry goods');
    form.controls.zone_id.setValue('zone-b');
    form.controls.zone_id.markAsDirty();
    fixture.detectChanges();

    await vi.waitFor(() => expect(quote).toHaveBeenCalledWith(expect.objectContaining({ pricing_zone_id: 'zone-b', distance_km: 0 })));
    component['submit']();

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ pricing_zone_id: 'zone-b' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('distance_total_m');
  });

  it('saves multiple cargo categories and sets stock transfer through the trip type', () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create });
    const trip = fixture.componentInstance;
    const form = trip['form'];
    form.patchValue({ weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one' });
    expect(trip['availableCategories']()).toEqual(['Dry goods', 'Stock transfer', 'Packaging']);
    trip['addTripCategory']('Dry goods');
    trip['addTripCategory']('Packaging');
    trip['addTripCategory']('dry GOODS');
    trip['selectStockTransfer']();
    fixture.detectChanges();

    expect(trip['availableCategories']()).toEqual([]);
    expect(trip['hasCargoCategory']()).toBe(true);
    trip['submit']();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      trip_categories: ['Dry goods', 'Packaging'], trip_type: 'stock_transfer', cargo: 'Dry goods, Packaging',
    }));
  });

  it('requires categories for new trips and preserves cargo text on uncategorized older trips', () => {
    const update = vi.fn(() => of({ id: 'previous' }));
    const existing = {
      id: 'previous', cargo: '12 pallets', origin: 'Warehouse', destination: 'Store',
      scheduled_at: '2026-12-01T08:00:00Z', weight_kg: 500, vehicle_id: 'one', driver_id: 'driver-one',
      status: 'scheduled',
    } as Trip;
    const fixture = mount(existing, { update });
    const trip = fixture.componentInstance;
    expect(trip['requiresCargoCategory']()).toBe(false);
    trip['submit']();
    expect(update).toHaveBeenCalledWith('previous', expect.objectContaining({ cargo: '12 pallets' }));

    TestBed.inject(TripDialog).create();
    fixture.detectChanges();
    expect(trip['requiresCargoCategory']()).toBe(true);
    expect(trip['hasCargoCategory']()).toBe(false);
  });

  it('omits the selected zone when a draft switches to stock transfer', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const quote = vi.fn(() => of({ cents: 300_000, source: 'stock_transfer' } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    form.patchValue({ weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one', zone_id: 'zone-b' });
    component['addTripCategory']('Dry goods');
    form.controls.zone_id.markAsDirty();
    form.controls.trip_type.setValue('stock_transfer');
    fixture.detectChanges();

    await vi.waitFor(() => expect(quote).toHaveBeenCalledWith(expect.objectContaining({ trip_type: 'stock_transfer', pricing_zone_id: null })));
    component['submit']();

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ trip_type: 'stock_transfer' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('pricing_zone_id');
  });

  it('defaults to a normal trip and follows the final store when stops are reordered', async () => {
    const fixture = mount();
    await fixture.whenStable();
    const trip = fixture.componentInstance;

    expect(trip['form'].controls.trip_type.value).toBe('normal');
    trip['addStop']('north');
    trip['addStop']('south');
    trip['addStop']('north');
    expect(trip['stops']().map((stop) => stop.store_id)).toEqual(['north', 'south', 'north']);
    expect(trip['destination']().place).toBe('North Road');

    trip['removeStop'](2);
    expect(trip['stops']().map((stop) => stop.store_id)).toEqual(['north', 'south']);
    expect(trip['destination']().place).toBe('South Road');

    trip['moveStop'](1, -1);
    expect(trip['stops']().map((stop) => stop.store_id)).toEqual(['south', 'north']);
    expect(trip['destination']().place).toBe('North Road');
    trip['removeStop'](1);
    expect(trip['destination']().place).toBe('South Road');

    trip['addStop']('bugo');
    expect(trip['destination']().place).toBe('BUGO HIGHWAY');
    trip['moveStop'](1, -1);
    expect(trip['destination']().place).toBe('South Road');
  });

  it('scrolls to the keyboard selection and adds the highlighted store without submitting', async () => {
    const fixture = mount(undefined, {}, undefined, true);
    await fixture.whenStable();
    const page = fixture.nativeElement as HTMLElement;
    const input = page.querySelector<HTMLInputElement>('[placeholder="Search by store number or name"]')!;
    const search = () => {
      input.value = 'store';
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    };
    const key = (key: string) => {
      input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
      fixture.detectChanges();
    };
    search();
    const results = page.querySelectorAll<HTMLElement>('[aria-label="Matching delivery stores"] li');
    const scroll = vi.fn();
    results[1].scrollIntoView = scroll;
    key('ArrowDown');
    key('ArrowDown');
    expect(scroll).toHaveBeenCalledWith({ block: 'nearest' });
    expect(input.getAttribute('aria-activedescendant')).toBe(results[1].firstElementChild!.id);
    key('ArrowUp');
    expect(results[0].firstElementChild!.getAttribute('aria-selected')).toBe('true');
    key('Enter');
    expect(fixture.componentInstance['stops']().map(stop => stop.store_id)).toEqual(['north']);
    search();
    expect(input.hasAttribute('aria-activedescendant')).toBe(false);
    key('Escape');
    expect(input.value).toBe('');
    expect(fixture.componentInstance['open']()).toBe(true);
  });

  it('moves a dragged stop across repeated stores and updates the final destination', async () => {
    const fixture = mount(undefined, {}, undefined, true);
    await fixture.whenStable();
    const trip = fixture.componentInstance;
    for (const id of ['south', 'north', 'bugo', 'north']) trip['addStop'](id);
    fixture.detectChanges();
    const list = fixture.debugElement.query(By.directive(CdkDropList));
    expect(list.nativeElement.querySelectorAll('.cdk-drag-handle')).toHaveLength(4);
    list.triggerEventHandler('cdkDropListDropped', { previousIndex: 0, currentIndex: 3 });
    expect(trip['stops']().map(stop => stop.store_id)).toEqual(['north', 'bugo', 'north', 'south']);
    expect(trip['destination']().place).toBe('South Road');
  });

  it('finds available delivery stores by number, name, and address and adds the only match on Enter', async () => {
    const fixture = mount();
    await fixture.whenStable();
    const trip = fixture.componentInstance;
    const search = trip['storeSearch'];
    const enter = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true });

    search.set('store');
    expect(trip['matchingStores']().map((store) => store.id)).toEqual(['north', 'south']);
    trip['selectMatchingStore'](enter);
    expect(enter.defaultPrevented).toBe(true);
    expect(trip['stops']()).toEqual([]);

    search.set('4180 buGo');
    expect(trip['matchingStores']().map((store) => store.id)).toEqual(['bugo']);
    trip['selectMatchingStore'](enter);
    expect(trip['stops']().map((stop) => stop.store_id)).toEqual(['bugo']);
    expect(trip['destination']().place).toBe('BUGO HIGHWAY');
    expect(search()).toBe('');

    search.set('4180');
    trip['selectMatchingStore'](enter);
    expect(trip['stops']().map((stop) => stop.store_id)).toEqual(['bugo', 'bugo']);
    search.set('South Road');
    expect(trip['matchingStores']().map((store) => store.id)).toEqual(['south']);
  });

  it.each(['stock_transfer', 'special'] as const)('omits previously selected stores when saving a %s trip', async (type) => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create });
    await fixture.whenStable();
    const trip = fixture.componentInstance;
    trip['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    trip['addStop']('north');
    trip['form'].patchValue({
      weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one', trip_type: type,
    });
    trip['addTripCategory']('Dry goods');
    fixture.detectChanges();

    trip['submit']();

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ trip_type: type, destination: 'North Road' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('store_ids');
  });

  it('hides delivery stores for existing Safe Express trips without pricing access', async () => {
    const existing = {
      id: 'previous', customer_id: 'safe', customer: 'Safe Express', status: 'scheduled',
      scheduled_at: '2026-11-25T08:00:00Z', destination: 'AURORA',
      delivery_stops: [{ store_id: 'north', name: 'North Store', address: 'North Road' }],
    } as unknown as Trip;
    const fixture = mount(existing, {}, undefined, true);
    await fixture.whenStable();
    const component = fixture.componentInstance;
    expect(fixture.nativeElement.textContent).not.toContain('Delivery stores (optional)');
    expect(component['deliveryStoresEnabled']()).toBe(false);
    expect(component['stops']()).toEqual(existing.delivery_stops);
    expect(component['analysisDraft']().store_ids).toEqual([]);
  });

  it('saves stores without requiring a fleet driver or vehicle on an existing trip', async () => {
    const oldTrip = {
      id: 'previous', status: 'delivered', destination: 'Recorded destination',
      scheduled_at: '2026-11-25T08:00:00Z', delivery_stops: [],
    } as unknown as Trip;
    const stop = { store_id: 'north', name: 'North Store', address: 'North Road' };
    const saved = { ...oldTrip, delivery_stops: [stop, stop] };
    const updateDeliveryStores = vi.fn(() => of(saved));
    const fixture = mount(oldTrip, { updateDeliveryStores });
    await fixture.whenStable();

    const trip = fixture.componentInstance;
    trip['addTripCategory']('Packaging');
    trip['addStop']('north');
    trip['addStop']('north');
    expect(trip['form'].controls.vehicle_id.invalid).toBe(true);
    expect(trip['destination']().place).toBe('Recorded destination');

    trip['saveDeliveryStores']();

    expect(updateDeliveryStores).toHaveBeenCalledWith('previous', ['north', 'north']);
    expect(trip['tripCategories']()).toEqual(['Packaging']);
    expect(trip['stops']()).toEqual([stop, stop]);
    expect(trip['stopsChanged']()).toBe(false);
    expect(trip['storeFeedback']()?.saved).toBe(true);
  });
});
