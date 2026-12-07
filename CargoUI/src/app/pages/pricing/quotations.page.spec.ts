import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of, Subject } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { QuoteBreakdown } from '../../models/pricing/pricing.model';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { fmt } from '../../shared/format';
import { LocationField } from '../../shared/location-field';
import { QuotationsPage } from './quotations.page';

it('prices the chosen route and truck and clears the total when the route changes', async () => {
  const result = new Subject<Partial<QuoteBreakdown>>();
  const quote = vi.fn(() => result);
  TestBed.configureTestingModule({ providers: [
    { provide: PricingService, useValue: {
      diesel: () => of({
        current: null, baseline_cents: 6500, band_floor_cents: 6000, sensitivity: 0.2,
        cap_bp: 1500, adjustment_bp: 0, capped: false, currency: 'PHP', card_cbm: 28,
      }),
      quote,
    } },
    { provide: RateCardService, useValue: {
      truckCategories: () => of({ data: [{ id: 'dry', name: 'Dry goods' }] }),
      truckSizes: () => of({ data: [{ id: 'small', name: 'Small', cbm: 17, status: 'active' }] }),
    } },
  ] });
  const fixture = TestBed.createComponent(QuotationsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const select = (name: string, value: string) => {
    const input = page.querySelector<HTMLSelectElement>(`select[formcontrolname="${name}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('change'));
  };
  const submit = () => [...page.querySelectorAll('button')]
    .find((button) => button.textContent?.trim() === 'Calculate quote')!.click();
  const [pickup, delivery] = fixture.debugElement.queryAll(By.directive(LocationField))
    .map((element) => element.componentInstance as LocationField);
  submit();
  fixture.detectChanges();
  expect(page.textContent).toContain('Pin both pickup and delivery');
  pickup.changed.emit({ place: 'Pickup', lat: 8.48, lng: 124.65 });
  delivery.changed.emit({ place: 'Drop off', lat: 8.35, lng: 124.86 });
  select('truck_category_id', 'dry');
  select('truck_size_id', 'small');
  submit();
  expect(quote).toHaveBeenCalledExactlyOnceWith({
    origin: { lat: 8.48, lng: 124.65 }, destination: { lat: 8.35, lng: 124.86 },
    truck_category_id: 'dry', truck_size_id: 'small', weight_kg: 0, pricing_zone_id: null,
  });

  result.next({
    cents: 530000, total_cents: 593600, vat_cents: 63600, currency: 'PHP', km: 42,
    distance_m: 41250, distance_source: 'estimate', fuel_adjustment_cents: 0, zone_alternatives: [],
  });
  await fixture.whenStable();
  expect(page.textContent).toContain(fmt.pesos(593600));
  expect(page.textContent).toContain('Estimated distance');

  const pickupInput = page.querySelector<HTMLInputElement>('app-location-field input')!;
  pickupInput.value = 'Different place';
  pickupInput.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.textContent).not.toContain(fmt.pesos(593600));
  submit();
  expect(quote).toHaveBeenCalledOnce();

  [...page.querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Enter distance')!.click();
  fixture.detectChanges();
  const distance = page.querySelector<HTMLInputElement>('input[formcontrolname="distance_km"]')!;
  distance.value = '45.5';
  distance.dispatchEvent(new Event('input'));
  submit();
  expect(quote).toHaveBeenLastCalledWith({
    distance_km: 45.5, truck_category_id: 'dry', truck_size_id: 'small', weight_kg: 0, pricing_zone_id: null,
  });
});
