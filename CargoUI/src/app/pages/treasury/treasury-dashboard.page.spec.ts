import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { TreasuryDashboardPage } from './treasury-dashboard.page';

it('switches reporting periods and inspects daily cash flows without changing the current balance', async () => {
  const history = Array.from({ length: 30 }, (_, i) => ({
    date: '2026-12-' + String(i + 1).padStart(2, '0'), balance_cents: 5000 + i * 100,
    inflow_cents: 100, outflow_cents: 0, entries: 1,
  }));
  const periods = [7, 30].map(days => ({
    days, inflow_cents: days * 100, outflow_cents: 0, change_cents: days * 100,
    previous_inflow_cents: days * 50, previous_outflow_cents: 0,
  }));
  const get = vi.fn(() => of({ total_cents: 7900, accounts: [], history, periods, recent: [] }));
  TestBed.configureTestingModule({ providers: [provideRouter([]), { provide: ApiService, useValue: { get } }] });
  const fixture = TestBed.createComponent(TreasuryDashboardPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(page.textContent).toContain('+100%');
  const spark = page.querySelector<HTMLButtonElement>('[aria-label="Explore Money In trend"]')!;
  spark.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home' }));
  fixture.detectChanges();
  expect(spark.querySelector('[role=tooltip]')?.textContent).toContain('Dec 1, 2026');
  spark.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
  fixture.detectChanges();
  expect(spark.querySelector('[role=tooltip]')?.textContent).toContain('Dec 2, 2026');
  spark.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
  fixture.detectChanges();
  expect(spark.querySelector('[role=tooltip]')).toBeNull();
  const days = page.querySelector<HTMLSelectElement>('[aria-label="Cash flow period"]')!;
  days.value = '7';
  days.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(page.textContent).toContain('₱79.00');
  expect(page.textContent).toContain('₱7.00');
  const cursor = page.querySelector<HTMLInputElement>('input[type="range"]')!;
  expect(cursor.max).toBe('6');
  cursor.value = '0';
  cursor.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(cursor.getAttribute('aria-valuetext')).toBe('2026-12-24 ₱73.00');
  expect(get).toHaveBeenCalledTimes(1);
});

it('shows each account share and hides only categories with no activity', () => {
  const unused = {
    name: 'Unused', historical: false, funded_cents: 0, spent_cents: 0, available_cents: 0, over_budget_cents: 0,
  };
  const account = {
    source: 'checking', balance_cents: 2500, shortfall_cents: 0, unallocated_cents: 2500,
    categories: [
      unused,
      { ...unused, name: 'Fuel', funded_cents: 5000, spent_cents: 5000 },
      { ...unused, name: 'Repairs', spent_cents: 1000, over_budget_cents: 1000 },
    ],
  };
  const get = () => of({ total_cents: 10000, accounts: [
    account, { ...account, source: 'savings', balance_cents: 7500, unallocated_cents: 7500, categories: [unused] },
  ] });
  TestBed.configureTestingModule({ providers: [provideRouter([]), { provide: ApiService, useValue: { get } }] });
  const fixture = TestBed.createComponent(TreasuryDashboardPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(page.querySelector('figure')?.textContent).toContain('25.0%');
  expect(page.querySelector('figure')?.textContent).toContain('75.0%');
  const toggle = page.querySelector<HTMLInputElement>('[role="switch"]')!;
  toggle.click();
  fixture.detectChanges();
  expect(page.textContent).not.toContain('Unused');
  expect(page.textContent).toContain('No category activity');
  expect(page.textContent).toContain('Fuel');
  expect(page.textContent).toContain('Repairs');
  expect(page.textContent).toContain('₱10.00 over budget');
  toggle.click();
  fixture.detectChanges();
  expect(page.textContent).toContain('Unused');
});

it('retries a failed dashboard and refreshes the available amount and account warnings', async () => {
  const category = {
    name: 'Fuel', historical: true, funded_cents: 50000, spent_cents: 10000,
    available_cents: 30000, over_budget_cents: 0,
  };
  const account = {
    source: 'cash_on_hand', balance_cents: 30000, shortfall_cents: 10000, unallocated_cents: 0,
    categories: [category],
  };
  const get = vi.fn()
    .mockReturnValueOnce(throwError(() => new Error('Offline')))
    .mockReturnValueOnce(of({ total_cents: 30000, accounts: [account] }))
    .mockReturnValueOnce(of({ total_cents: 0, accounts: [{
      ...account, balance_cents: 0, shortfall_cents: 0,
      categories: [{ ...category, spent_cents: 52000, available_cents: 0, over_budget_cents: 2000 }],
    }] }));
  TestBed.configureTestingModule({ providers: [provideRouter([]), { provide: ApiService, useValue: { get } }] });
  const fixture = TestBed.createComponent(TreasuryDashboardPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  expect(get).toHaveBeenCalledWith('finance/treasury-dashboard');
  expect(page.querySelector('[role="alert"]')?.textContent).toContain('Could not load Treasury balances');
  page.querySelector('button')!.click();
  await fixture.whenStable();
  expect(page.textContent).toContain('Cash on Hand');
  expect(page.textContent).toContain('Funding shortfall of ₱100.00');
  expect(page.textContent).toContain('Previous name');
  expect(page.querySelector('dd')?.textContent).toContain('₱300.00');
  page.querySelector('button')!.click();
  await fixture.whenStable();
  expect(page.textContent).not.toContain('Funding shortfall');
  expect(page.querySelector('figure svg')).toBeNull();
  expect(page.textContent).toContain('₱20.00 over budget');
  expect(page.querySelector('dd')?.textContent).toContain('₱0.00');
});
