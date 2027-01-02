import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, Subject } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { fmt } from '../../shared/format';
import { CoopDashboardPage } from './coop-dashboard.page';

const paid = { count: 1, amount_cents: 103000, principal_cents: 100000, interest_cents: 3000 };
const approved = { count: 1, amount_cents: 105000, principal_cents: 100000, interest_cents: 5000 };

async function mount(empty = false) {
  const get = vi.fn((_path: string, query: { status: string }) => of({
    paid, approved, can_see_names: true,
    entries: empty ? [] : [{
      id: 'row', employee: 'Ana Cruz', reference: 'PAY-1', on: '2026-12-01', category: 'crew_loan',
      installment: 2, term: 3, remaining_cents: 500, ...(query.status === 'approved' ? approved : paid),
    }],
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]), { provide: ApiService, useValue: { get } },
  ] });
  const fixture = TestBed.createComponent(CoopDashboardPage);
  fixture.detectChanges();
  await fixture.whenStable();
  return { fixture, page: fixture.nativeElement as HTMLElement, get };
}

it('separates principal and interest collected from deductions awaiting payroll', async () => {
  const { page, fixture, get } = await mount();
  const payments = () => page.querySelector('li')?.textContent;
  expect(payments()).toContain('Ana Cruz');
  expect(payments()).toContain('Crew balance loan');
  expect(payments()).toContain('2 of 3');
  expect(payments()).toContain('Installment balance today');
  expect(payments()).toContain(fmt.pesos(100000));
  expect(payments()).toContain(fmt.pesos(3000));
  expect(payments()).toContain(fmt.pesos(103000));
  page.querySelector<HTMLButtonElement>('button[aria-pressed=false]')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('finance/coop/dashboard', expect.objectContaining({ status: 'approved' }));
  expect(payments()).toContain(fmt.pesos(5000));
  expect(page.querySelector('dl')?.textContent).toContain(fmt.pesos(3000));
  expect(payments()).not.toContain('Installment balance today');
});

it('requests the chosen month and type and can reset the interest filter', async () => {
  const { page, fixture, get } = await mount(true);
  const month = page.querySelector<HTMLInputElement>('input[type=month]')!;
  month.value = '2026-12';
  month.dispatchEvent(new Event('change'));
  const kind = page.querySelector('select')!;
  kind.value = 'mart_loan';
  kind.dispatchEvent(new Event('change'));
  page.querySelector<HTMLInputElement>('input[type=checkbox]')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('finance/coop/dashboard', expect.objectContaining({
    month: '2026-12', kind: 'mart_loan', interest_only: 1, page: 1,
  }));
  expect(page.textContent).toContain('No payments found');
  Array.from(page.querySelectorAll('button')).find(button => button.textContent.trim() === 'Clear filters')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('finance/coop/dashboard', expect.objectContaining({
    month: '', kind: '', interest_only: 0, page: 1,
  }));
});

it('keeps the current rows, tab and pager mounted until the next response', async () => {
  const pending = new Subject<unknown>();
  const get = vi.fn(() => pending.asObservable());
  TestBed.configureTestingModule({ providers: [
    provideRouter([]), { provide: ApiService, useValue: { get } },
  ] });
  const fixture = TestBed.createComponent(CoopDashboardPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  await fixture.whenStable();
  const result = {
    paid: { ...paid, count: 12 }, approved, can_see_names: true,
    entries: [{ id: 'one', employee: 'Ana Cruz', on: '2026-12-01', category: 'loan', ...paid }],
  };
  pending.next(result);
  await fixture.whenStable();
  const section = page.querySelector('section')!;
  const row = page.querySelector('li')!;
  const pager = page.querySelector('app-table-pager')!;
  const tab = page.querySelector<HTMLButtonElement>('button[aria-pressed=true]')!;
  tab.click();
  await fixture.whenStable();
  expect(get).toHaveBeenCalledTimes(1);

  pager.querySelector<HTMLButtonElement>('button[aria-label="Next page"]')!.click();
  await fixture.whenStable();
  expect(get).toHaveBeenLastCalledWith('finance/coop/dashboard', expect.objectContaining({ page: 2 }));
  expect(section.getAttribute('aria-busy')).toBe('true');
  expect(page.querySelector('app-skeleton-rows')).toBeNull();
  expect(page.querySelector('li')).toBe(row);
  expect(page.querySelector('app-table-pager')).toBe(pager);
  expect(pager.textContent).toContain('1 / 2');

  pending.next({ ...result, entries: [{ ...result.entries[0], id: 'two', employee: 'Luis Cruz' }] });
  await fixture.whenStable();
  expect(section.getAttribute('aria-busy')).toBe('false');
  expect(page.querySelector('li')?.textContent).toContain('Luis Cruz');
  expect(pager.textContent).toContain('2 / 2');

  page.querySelector<HTMLButtonElement>('button[aria-pressed=false]')!.click();
  await fixture.whenStable();
  expect(page.querySelector('button[aria-pressed=true]')).toBe(tab);
  expect(page.querySelector('li')?.textContent).toContain('Luis Cruz');
  pending.next({ ...result, entries: [] });
  await fixture.whenStable();
  expect(tab.getAttribute('aria-pressed')).toBe('false');
  expect(page.querySelector('section')).toBe(section);
  expect(page.textContent).toContain('No approved deductions');
});
