import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { CompanyRates } from '../../models/identity/identity.model';
import { CompanyService } from '../../services/identity/company.service';
import { RatesCard } from './rates-card';

it('saves and clears the TIN without setting rate overrides', async () => {
  const rates: CompanyRates = {
    trucker_commission_bp: 1200,
    billing_terms_days: 30,
    vat_registered: true,
    vat_rate_bp: 1200,
    withholding_rate_bp: 200,
    prices_include_vat: false,
    currency: 'PHP',
  };
  const company = { rates, rate_defaults: rates, tin: '008-123-456-000' };
  const updateProfile = vi.fn((changes: Partial<typeof company>) => of({ ...company, ...changes }));
  TestBed.configureTestingModule({
    providers: [{ provide: CompanyService, useValue: { show: () => of(company), updateProfile } }],
  });

  const fixture = TestBed.createComponent(RatesCard);
  const page = fixture.nativeElement as HTMLElement;
  await fixture.whenStable();
  const tin = page.querySelector<HTMLInputElement>('input[formcontrolname="tin"]')!;
  const save = [...page.querySelectorAll('button')].find(
    (button) => button.textContent?.trim() === 'Save changes',
  )!;

  expect(tin.value).toBe(company.tin);
  expect(save.disabled).toBe(true);

  tin.value = ' 009-876-543-000 ';
  tin.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  save.click();
  await fixture.whenStable();

  expect(updateProfile).toHaveBeenNthCalledWith(1, { tin: '009-876-543-000' });
  expect(tin.value).toBe('009-876-543-000');

  tin.value = '';
  tin.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  save.click();
  await fixture.whenStable();

  expect(updateProfile).toHaveBeenNthCalledWith(2, { tin: null });
  expect(save.disabled).toBe(true);
});
