import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { Estimate } from '../../../../../shared/quotations/estimate';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { PublishedPricingResponse, PublishedPricingService, QuotationResolution } from '../../services/pricing/published-pricing.service';
import { QuotationsWorkspace } from './quotations-workspace';

it('opens the published default, calculates without a customer and still offers trip pricing', async () => {
  const catalog: PublishedPricingResponse = {
    available: true,
    default_source: 'published',
    catalog: {
      id: 'road2go-2026',
      label: 'Road2Go 2026',
      rates: { general: [{ id: 'cebu-visayas', place: 'Cebu', area: 'Visayas', minimum: 1200, unitRate: 60, bulkRate: 45, page: 1 }] },
    },
  };
  const loadTripZones = vi.fn(() => of({ data: [] }));
  const recorded: QuotationResolution[] = [];
  const recordResolution = vi.fn((estimate: Estimate) => {
    const row = { id: 'resolution', date: '2026-12-17', number: '12172026- Series 0.00001', estimate };
    recorded.push(row);
    return of(row);
  });
  TestBed.configureTestingModule({ providers: [
    provideRouter([{ path: 'quotations', component: QuotationsWorkspace }]),
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: PublishedPricingService, useValue: {
      load: () => of(catalog),
      recordResolution,
      resolutions: () => of({ rows: recorded, page: 1, last_page: 1 }),
    } },
    { provide: PricingService, useValue: { diesel: () => of(null), list: loadTripZones } },
    { provide: RateCardService, useValue: { truckCategories: () => of({ data: [] }), truckSizes: () => of({ data: [] }) } },
  ] });
  const harness = await RouterTestingHarness.create('/quotations');
  await harness.fixture.whenStable();
  const page = harness.routeNativeElement!;
  const lane = page.querySelector<HTMLSelectElement>('select[formcontrolname="laneId"]')!;
  lane.value = 'cebu-visayas';
  lane.dispatchEvent(new Event('change'));
  const weight = page.querySelector<HTMLInputElement>('input[formcontrolname="quantity"]')!;
  weight.value = '10';
  weight.dispatchEvent(new Event('input'));
  weight.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();

  expect(page.textContent).toContain('Manila → Cebu');
  expect(page.textContent).toContain('₱1,792.00');
  expect(page.textContent).toContain('TFI) is pending');
  expect(page.textContent).toContain('₱1,200.00 minimum + 5 kg × ₱60.00/kg');
  expect(loadTripZones).not.toHaveBeenCalled();

  const issue = () => {
    const button = [...page.querySelectorAll('button')].find((option) => option.textContent?.trim() === 'Record resolution')!;
    button.click();
  };
  issue();
  await harness.fixture.whenStable();
  expect(recordResolution).not.toHaveBeenCalled();
  expect(page.textContent).toContain('cargo description, pickup address, delivery address, resolution statement');

  for (const [field, value] of Object.entries({
    cargo: 'Two boxes', pickupAddress: 'Manila depot', deliveryAddress: 'Cebu depot', resolution: 'Confirm loading.',
  })) {
    const input = page.querySelector<HTMLInputElement>(`[formcontrolname="${field}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }
  weight.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await harness.fixture.whenStable();
  issue();
  await harness.fixture.whenStable();
  expect(recordResolution).toHaveBeenCalledOnce();
  expect(page.textContent).toContain('12172026- Series 0.00001');

  await harness.navigateByUrl('/quotations?pricing=resolutions');
  await harness.fixture.whenStable();
  expect(page.textContent).toContain('Recorded quotation');
  expect(page.textContent).toContain('Confirm loading.');

  await harness.navigateByUrl('/quotations?pricing=distance');
  await harness.fixture.whenStable();
  expect(page.textContent).toContain('Trip quote');
  expect(loadTripZones).toHaveBeenCalledOnce();
});
