import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, Subject } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { fmt } from '../../shared/format';
import { CoopPage } from './coop.page';

it.each([true, false])('shows COOP activity and gates funding and release actions (access %s)', async (allowed) => {
  const get = vi.fn(() => of({
    fund_version: 2, balance_cents: 30000, pending_cents: 90000, approved_cents: 45000, page: 1, last_page: 2,
    entries: [{ id: 1, kind: 'cash_advance_payout', amount_cents: -10000, reference: 'CA-012' }],
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: ApiService, useValue: { get } },
    { provide: IdentityService, useValue: { can: () => allowed, has: () => allowed } },
  ] });
  const fixture = TestBed.createComponent(CoopPage);
  fixture.detectChanges();
  await fixture.whenStable();
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.textContent).toContain('CA-012');
  expect(page.textContent).toContain('−' + fmt.pesos(10000));
  expect(page.querySelector('[role=status]')?.textContent).toContain(fmt.pesos(15000));
  expect(page.textContent?.includes('Set current balance')).toBe(allowed);
  expect(page.querySelectorAll('a')).toHaveLength(allowed ? 2 : 0);
  if (allowed) expect(page.querySelector('a[href*="transfer=coop"]')).toBeTruthy();
  [...page.querySelectorAll('button')].find(button => button.textContent.trim() === 'Next')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('finance/coop', { page: 2 });
});

it('previews the difference and saves the full current COOP balance only once', async () => {
  const initial = { fund_version: 6, balance_cents: 50000, pending_cents: 0, approved_cents: 0, page: 1, last_page: 1, entries: [] };
  const get = vi.fn().mockReturnValueOnce(of(initial)).mockReturnValue(of({
    ...initial, fund_version: 7, balance_cents: 100025,
    entries: [{ id: 1, kind: 'balance_edit', detail: 'Finance user', amount_cents: 50025 }],
  }));
  const result = new Subject<unknown>();
  const put = vi.fn(() => result.asObservable());
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: ApiService, useValue: { get, put } },
    { provide: IdentityService, useValue: { can: (key: string) => key === 'finance.manage', has: () => false } },
  ] });
  const fixture = TestBed.createComponent(CoopPage);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const button = (label: string) => [...page.querySelectorAll('button')].find(b => b.textContent.trim() === label)!;
  button('Set current balance').click();
  await fixture.whenStable();
  const input = page.querySelector<HTMLInputElement>('input[moneyInput]')!;
  for (const value of ['-9', '1.235', '500', '']) {
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await fixture.whenStable();
    expect(button('Save balance').disabled).toBe(true);
  }
  input.value = '1000.25';
  input.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.textContent).toContain('+' + fmt.pesos(50025));
  const save = button('Save balance');
  save.click();
  save.click();
  expect(put).toHaveBeenCalledExactlyOnceWith('finance/coop/balance', { balance_cents: 100025, fund_version: 6 });
  result.next({});
  result.complete();
  await fixture.whenStable();
  expect(page.querySelector('input[moneyInput]')).toBeNull();
  expect(page.textContent).toContain(fmt.pesos(100025));
  expect(page.textContent).toContain('COOP balance adjustment');
  expect(page.textContent).toContain('Finance user');
});
