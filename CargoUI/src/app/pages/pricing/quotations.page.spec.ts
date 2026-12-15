import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { of, Subject } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { QuoteBreakdown } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { fmt } from '../../shared/format';
import { LocationField } from '../../shared/location-field';
import { QuotationsPage } from './quotations.page';

it('prices the chosen route, vehicle, and drops and links pricing managers to Settings', async () => {
  const result = new Subject<Partial<QuoteBreakdown>>();
  const quote = vi.fn(() => result);
  const list = vi.fn(() => of({ data: [
    { id: 'shared', name: 'Shared zone', band: '1 – 80 km' },
    { id: 'zone-b', name: 'Zone B', band: '41 – 80 km', truck_category_id: 'dry' },
    { id: 'cold-zone', name: 'Cold zone', band: '1 – 40 km', truck_category_id: 'cold' },
  ] }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'pricing.manage' } },
    { provide: PricingService, useValue: {
      diesel: () => of({
        current: null, baseline_cents: 6500, band_floor_cents: 6000, sensitivity: 0.2,
        cap_bp: 1500, adjustment_bp: 0, capped: false, currency: 'PHP', card_cbm: 28,
      }),
      list,
      quote,
    } },
    { provide: RateCardService, useValue: {
      truckCategories: () => of({ data: [{ id: 'dry', name: 'Dry goods' }, { id: 'cold', name: 'Reefer' }] }),
      truckSizes: () => of({ data: [{ id: 'small', name: 'Small', cbm: 17, status: 'active' }] }),
    } },
  ] });
  const fixture = TestBed.createComponent(QuotationsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(list).toHaveBeenCalledWith({ page: 1, per_page: 100, status: 'active' });
  const select = (name: string, value: string) => {
    const input = page.querySelector<HTMLSelectElement>(`select[formcontrolname="${name}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('change'));
  };
  const click = (label: string) => [...page.querySelectorAll('button')]
    .find((button) => button.textContent?.trim() === label)!.click();
  const submit = () => click('Calculate quote');
  const enterNumber = (name: string, value: string) => {
    const input = page.querySelector<HTMLInputElement>(`input[formcontrolname="${name}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  const [pickup, delivery] = fixture.debugElement.queryAll(By.directive(LocationField))
    .map((element) => element.componentInstance as LocationField);
  submit();
  fixture.detectChanges();
  expect(page.textContent).toContain('Pin both pickup and delivery');
  pickup.changed.emit({ place: 'Pickup', lat: 8.48, lng: 124.65 });
  delivery.changed.emit({ place: 'Drop off', lat: 8.35, lng: 124.86 });
  select('truck_category_id', 'dry');
  select('truck_size_id', 'small');
  enterNumber('drop_count', '0');
  submit();
  fixture.detectChanges();
  expect(page.textContent).toContain('Enter a whole number of delivery drops');
  expect(quote).not.toHaveBeenCalled();
  enterNumber('drop_count', '3');
  submit();
  expect(quote).toHaveBeenCalledExactlyOnceWith({
    origin: { lat: 8.48, lng: 124.65 }, destination: { lat: 8.35, lng: 124.86 },
    truck_category_id: 'dry', truck_size_id: 'small', weight_kg: 0, pricing_zone_id: null, drop_count: 3,
  });

  result.next({
    trip_rate_cents: 505000, cents: 530000, total_cents: 593600, vat_cents: 63600, currency: 'PHP', km: 42,
    distance_m: 41250, distance_source: 'estimate', fuel_adjustment_cents: 96000, fuel_rule: 'step',
    card_cents: 409000, zone_alternatives: [],
    diesel: { price_per_litre_cents: 8400, effective_on: '2026-12-15', baseline_cents: 4300, step_cents: 2341, pesos_above_baseline: 41 },
    drops: { count: 3, additional_count: 2, rate_cents: 12500, charge_cents: 25000 },
  });
  await fixture.whenStable();
  expect(page.textContent).toContain(fmt.pesos(593600));
  expect(page.textContent).toContain('Fuel-adjusted trip rate');
  expect(page.textContent).toContain(fmt.pesos(505000));
  expect(page.textContent).toContain(`Uses fuel pricing effective ${fmt.date('2026-12-15')}`);
  expect(page.textContent).not.toContain(fmt.pesos(409000));
  expect(page.textContent).not.toContain(fmt.pesos(96000));
  expect(page.textContent).toContain('Estimated distance');
  expect(page.textContent).toContain('Additional drops');
  expect(page.textContent).toContain(fmt.pesos(25000));

  const pickupInput = page.querySelector<HTMLInputElement>('app-location-field input')!;
  pickupInput.value = 'Different place';
  pickupInput.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.textContent).not.toContain(fmt.pesos(593600));
  submit();
  expect(quote).toHaveBeenCalledOnce();

  click('Enter distance');
  fixture.detectChanges();
  const zoneSelect = page.querySelector<HTMLSelectElement>('select[formcontrolname="pricing_zone_id"]')!;
  expect(zoneSelect.value).toBe('');
  expect([...zoneSelect.options].map((option) => option.value)).toEqual(['', 'zone-b']);
  expect(zoneSelect.options[1].textContent).toContain('Zone B · 41 – 80 km');
  select('pricing_zone_id', 'zone-b');
  enterNumber('distance_km', '45.5');
  submit();
  expect(quote).toHaveBeenLastCalledWith({
    distance_km: 45.5, truck_category_id: 'dry', truck_size_id: 'small', weight_kg: 0, pricing_zone_id: 'zone-b', drop_count: 3,
  });
  select('truck_category_id', 'cold');
  fixture.detectChanges();
  expect([...zoneSelect.options].map((option) => option.value)).toEqual(['', 'cold-zone']);
  expect(zoneSelect.value).toBe('');
  submit();
  expect(quote).toHaveBeenLastCalledWith(expect.objectContaining({ truck_category_id: 'cold', pricing_zone_id: null }));

  const settings = [...page.querySelectorAll('a')].find((link) => link.textContent?.trim() === 'Quote settings');
  expect(settings?.getAttribute('href')).toBe('/settings?category=billing-and-pricing');
  expect(page.querySelector('input[formcontrolname="dropRate"]')).toBeNull();
});
