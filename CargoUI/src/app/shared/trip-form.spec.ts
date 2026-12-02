import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { describe, expect, it, vi } from 'vitest';

import { QuoteBreakdown } from '../models/pricing/pricing.model';
import { Trip, TripPayload } from '../models/trip/trip.model';
import { CustomerService } from '../services/customer/customer.service';
import { DriverService } from '../services/driver/driver.service';
import { IdentityService } from '../services/identity/identity.service';
import { PricingService } from '../services/pricing/pricing.service';
import { DeliveryStoreService } from '../services/trip/delivery-store.service';
import { TripService } from '../services/trip/trip.service';
import { VehicleService } from '../services/vehicle/vehicle.service';
import { TripDialog } from './trip-dialog';
import { TripForm } from './trip-form';

describe('trip draft vehicle changes', () => {
  function mount(existing?: Trip, trips = {}, pricing?: Partial<PricingService>) {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        { provide: TripService, useValue: trips },
        {
          provide: VehicleService,
          useValue: {
            list: () =>
              of({
                data: [
                  { id: 'one', driver_id: 'driver-one', driver_name: 'Driver One' },
                  { id: 'two', driver_id: 'driver-two', driver_name: 'Driver Two' },
                ],
              }),
          },
        },
        { provide: DriverService, useValue: { crew: () => of({ data: [] }) } },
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
        { provide: IdentityService, useValue: { can: (permission: string) => !!pricing && permission === 'pricing.view' } },
        { provide: PricingService, useValue: pricing ?? {} },
      ],
    });

    TestBed.overrideComponent(TripForm, { set: { template: '' } });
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
      cargo: '12 pallets',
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
      cargo: '12 pallets',
      weight_kg: 1800,
      customer_id: 'customer',
      scheduled_at: '2026-12-01T08:00',
    });
    expect(component['helpers']()).toEqual(['helper']);
    expect(component['origin']().lat).toBe(7.8);
  });

  it('keeps an explicitly chosen driver when another truck is selected', () => {
    const fixture = mount();
    const component = fixture.componentInstance;
    const form = component['form'];
    form.controls.vehicle_id.setValue('one');
    fixture.detectChanges();
    form.controls.driver_id.setValue('manual-driver');
    form.controls.driver_id.markAsDirty();
    form.controls.vehicle_id.setValue('two');
    fixture.detectChanges();

    expect(form.controls.driver_id.value).toBe('manual-driver');
    expect(component['swapping']()).toBe(true);
  });

  it('previews and saves a selected zone with kilometers left blank', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const quote = vi.fn(() => of({ cents: 523_000 } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    component['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    component['destination'].set({ place: 'Store', lat: null, lng: null });
    form.patchValue({ cargo: 'Dry goods', weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one' });
    form.controls.zone_id.setValue('zone-b');
    form.controls.zone_id.markAsDirty();
    fixture.detectChanges();

    await vi.waitFor(() => expect(quote).toHaveBeenCalledWith(expect.objectContaining({ pricing_zone_id: 'zone-b', distance_km: 0 })));
    component['submit']();

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ pricing_zone_id: 'zone-b' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('distance_total_m');
  });

  it('omits the selected zone when a draft switches to stock transfer', async () => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const quote = vi.fn(() => of({ cents: 300_000, source: 'stock_transfer' } as QuoteBreakdown));
    const fixture = mount(undefined, { create }, { list: () => of({ data: [] }), quote });
    const component = fixture.componentInstance;
    const form = component['form'];
    form.patchValue({ cargo: 'Dry goods', weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one', zone_id: 'zone-b' });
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

  it.each(['stock_transfer', 'special'] as const)('omits previously selected stores when saving a %s trip', async (type) => {
    const create = vi.fn((_payload: TripPayload) => of({ id: 'new-trip' }));
    const fixture = mount(undefined, { create });
    await fixture.whenStable();
    const trip = fixture.componentInstance;
    trip['origin'].set({ place: 'Warehouse', lat: null, lng: null });
    trip['addStop']('north');
    trip['form'].patchValue({
      cargo: 'Dry goods', weight_kg: 500, scheduled_at: '2026-12-01T08:00', vehicle_id: 'one', trip_type: type,
    });
    fixture.detectChanges();

    trip['submit']();

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ trip_type: type, destination: 'North Road' }));
    expect(create.mock.lastCall?.[0]).not.toHaveProperty('store_ids');
  });

  it('saves stores without requiring a fleet driver or vehicle on an existing trip', async () => {
    const oldTrip = {
      id: 'previous', status: 'delivered', destination: 'Recorded destination',
      scheduled_at: '2026-11-25T08:00:00Z', delivery_stops: [],
    } as unknown as Trip;
    const stop = { store_id: 'north', name: 'North Store', address: 'North Road' };
    const saved = { ...oldTrip, delivery_stops: [stop] };
    const updateDeliveryStores = vi.fn(() => of(saved));
    const fixture = mount(oldTrip, { updateDeliveryStores });
    await fixture.whenStable();

    const trip = fixture.componentInstance;
    trip['form'].controls.cargo.setValue('Unsaved cargo edit');
    trip['addStop']('north');
    expect(trip['form'].controls.vehicle_id.invalid).toBe(true);
    expect(trip['destination']().place).toBe('Recorded destination');

    trip['saveDeliveryStores']();

    expect(updateDeliveryStores).toHaveBeenCalledWith('previous', ['north']);
    expect(trip['form'].controls.cargo.value).toBe('Unsaved cargo edit');
    expect(trip['stops']()).toEqual([stop]);
    expect(trip['stopsChanged']()).toBe(false);
    expect(trip['storeFeedback']()?.saved).toBe(true);
  });
});
