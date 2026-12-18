import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CustomerFuelPreference } from '../../models/pricing/pricing.model';
import { PricingService } from '../../services/pricing/pricing.service';
import { CustomerFuelPreferencePanel } from './customer-fuel-preference';

it('validates and saves a fixed diesel price for the customer in centavos', async () => {
  const save = vi.fn((_id: string, preference: CustomerFuelPreference) => of(preference));
  TestBed.configureTestingModule({
    providers: [{ provide: PricingService, useValue: { saveCustomerFuelPreference: save } }],
  });

  const fixture = TestBed.createComponent(CustomerFuelPreferencePanel);
  fixture.componentRef.setInput('customerId', 'cdi');
  fixture.componentRef.setInput('preference', { mode: 'live', price_per_litre_cents: null });
  fixture.componentRef.setInput('editable', true);
  fixture.componentRef.setInput('currency', 'PHP');
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const mode = page.querySelector<HTMLSelectElement>('select')!;
  expect(mode.value).toBe('live');
  mode.value = 'fixed';
  mode.dispatchEvent(new Event('change'));
  await fixture.whenStable();

  const submit = () => page.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  submit();
  await fixture.whenStable();
  expect(save).not.toHaveBeenCalled();
  expect(page.textContent).toContain('Enter a price from 0.01');

  const price = page.querySelector<HTMLInputElement>('input[formcontrolname="price"]')!;
  price.value = '63.25';
  price.dispatchEvent(new Event('input', { bubbles: true }));
  submit();
  await fixture.whenStable();
  expect(save).toHaveBeenCalledExactlyOnceWith('cdi', { mode: 'fixed', price_per_litre_cents: 6325 });
  expect(page.textContent).toContain('Fuel preference saved.');
  expect(page.querySelector<HTMLButtonElement>('button[type="submit"]')?.disabled).toBe(true);
});
