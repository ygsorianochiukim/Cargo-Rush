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

it('prices the chosen route, vehicle, and drops and lets a pricing manager save the rate', async () => {
  const result = new Subject<Partial<QuoteBreakdown>>();
  const quote = vi.fn(() => result);
  const list = vi.fn(() => of({ data: [
    { id: 'shared', name: 'Shared zone', band: '1 – 80 km' },
    { id: 'zone-b', name: 'Zone B', band: '41 – 80 km', truck_category_id: 'dry' },
    { id: 'cold-zone', name: 'Cold zone', band: '1 – 40 km', truck_category_id: 'cold' },
  ] }));
  const quoteSettings = vi.fn(() => of({ additional_drop_cents: 12500 }));
  const saveQuoteSettings = vi.fn((settings) => of(settings));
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
      quoteSettings,
      saveQuoteSettings,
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
    cents: 530000, total_cents: 593600, vat_cents: 63600, currency: 'PHP', km: 42,
    distance_m: 41250, distance_source: 'estimate', fuel_adjustment_cents: 0, zone_alternatives: [],
    drops: { count: 3, additional_count: 2, rate_cents: 12500, charge_cents: 25000 },
  });
  await fixture.whenStable();
  expect(page.textContent).toContain(fmt.pesos(593600));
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

  const quoteTab = page.querySelector<HTMLButtonElement>('#trip-quote-tab')!;
  const settingsTab = page.querySelector<HTMLButtonElement>('#quote-settings-tab')!;
  const quotePanel = page.querySelector<HTMLElement>('#trip-quote-panel')!;
  const settingsPanel = page.querySelector<HTMLElement>('#quote-settings-panel')!;
  expect(quoteTab.getAttribute('aria-selected')).toBe('true');
  expect(settingsPanel.hidden).toBe(true);
  expect(quoteSettings).not.toHaveBeenCalled();

  quoteTab.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
  fixture.detectChanges();
  expect(settingsTab.getAttribute('aria-selected')).toBe('true');
  expect(quotePanel.hidden).toBe(true);
  expect(settingsPanel.hidden).toBe(false);
  expect(page.querySelector<HTMLInputElement>('input[formcontrolname="dropRate"]')?.value).toBe('125');
  enterNumber('dropRate', '175.5');
  click('Trip quote');
  fixture.detectChanges();
  expect(quotePanel.hidden).toBe(false);
  expect(settingsPanel.hidden).toBe(true);
  expect(quotePanel.querySelector<HTMLInputElement>('input[formcontrolname="distance_km"]')?.value).toBe('45.5');
  expect(quotePanel.querySelector<HTMLInputElement>('input[formcontrolname="drop_count"]')?.value).toBe('3');

  click('Quote settings');
  fixture.detectChanges();
  expect(quoteSettings).toHaveBeenCalledOnce();
  expect(settingsPanel.querySelector<HTMLInputElement>('input[formcontrolname="dropRate"]')?.value).toBe('175.5');
  click('Save rate');
  expect(saveQuoteSettings).toHaveBeenCalledExactlyOnceWith({ additional_drop_cents: 17550 });
  await fixture.whenStable();
  expect(page.textContent).toContain('Rate saved.');
});
