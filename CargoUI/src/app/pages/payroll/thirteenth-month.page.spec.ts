import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { fmt } from '../../shared/format';
import { ThirteenthMonthPage } from './thirteenth-month.page';

const employee = {
  id: 'emp', name: 'Ana Cruz', employee_no: 'E01', active: true, position: 'Driver',
  basic_cents: 1200000, adjustment_cents: 0, outside_cents: 0, paid_cents: 0,
  earned_cents: 100000, balance_cents: 100000, draft_cents: 240000, reviewed: false,
  version: null, periods: [], history: [],
};

async function mount(manage = true) {
  const get = vi.fn((url: string) => of(url.startsWith('finance/')
    ? { cash_on_hand: ['Operational'] } : { employees: [employee] }));
  const post = vi.fn((_url: string, data: { action: string }) => of({
    ...employee, version: 'reviewed', reviewed: true,
    ...(data.action === 'pay' ? { paid_cents: 100000, balance_cents: 0 } : {}),
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]), { provide: ApiService, useValue: { get, post } },
    { provide: IdentityService, useValue: { has: () => manage } },
  ] });
  const fixture = TestBed.createComponent(ThirteenthMonthPage);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const button = (text: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.includes(text))!;
  const fill = async (selector: string, value: string) => {
    const field = page.querySelector<HTMLInputElement>(selector)!;
    field.value = value;
    field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input'));
    await fixture.whenStable();
  };
  return { page, fixture, get, post, button, fill };
}

it('keeps draft estimates out of totals and read-only users out of payments', async () => {
  const { page, fixture, get, button } = await mount(false);
  expect(page.querySelector('tbody')?.textContent).toContain(fmt.pesos(20000));
  expect(page.querySelector('dl')?.textContent).not.toContain(fmt.pesos(20000));
  const year = Number(get.mock.calls[0][0].split('/').pop());
  page.querySelector<HTMLButtonElement>('[aria-label="Previous year"]')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('payroll/thirteenth-month/' + (year - 1));
  button('View').click();
  await fixture.whenStable();
  expect(button('Save review')).toBeUndefined();
  expect(page.querySelector<HTMLInputElement>('input[moneyInput]')?.disabled).toBe(true);
});

it('requires a saved review, an account, a budget and verified withholding before paying', async () => {
  const { page, fixture, post, button, fill } = await mount();
  button('Review').click();
  await fixture.whenStable();
  expect(button('Save review').disabled).toBe(true);
  page.querySelector<HTMLInputElement>('input[type=checkbox]')!.click();
  await fixture.whenStable();
  button('Save review').click();
  await fixture.whenStable();
  expect(post).toHaveBeenCalledTimes(1);
  expect(button('Record').disabled).toBe(true);
  await fill('app-modal select', 'cash_on_hand');
  await fill('app-budget-subcategory select', 'Operational');
  expect(button('Record').disabled).toBe(true);
  await fill('app-modal input[moneyInput]', '10.25');
  expect(button('Record').textContent).toContain(fmt.pesos(98975));
  button('Record').click();
  await fixture.whenStable();
  expect(post).toHaveBeenLastCalledWith(expect.stringContaining('/emp'), expect.objectContaining({
    action: 'pay', version: 'reviewed', gross_cents: 100000, withheld_cents: 1025,
    funding_source: 'cash_on_hand', budget_subcategory: 'Operational',
  }));
  expect(page.querySelector('[role=status]')?.textContent).toContain('Payment recorded');
});
