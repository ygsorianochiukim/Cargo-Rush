import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { ApiService } from '../../services/shared/api.service';
import { FundReleasesPage } from './fund-releases.page';

it.each(['loan', 'cash_advance'])('releases an approved %s with its funding rules and payment reference', async (kind) => {
  const postVoid = vi.fn(() => of(undefined));
  const row = { id: 'request-1', kind, requester: { name: 'Ana Cruz' }, amount_cents: 20000 };
  TestBed.configureTestingModule({ providers: [{ provide: ApiService, useValue: {
    get: (path: string) => path === 'finance/budget-categories'
      ? of({ checking: ['Vehicle Repairs'], cash_on_hand: ['Loans', 'Operational'], savings: ['Others'] })
      : of(postVoid.mock.calls.length ? [] : [row]),
    envelope: () => of({ data: [{ start: '2026-12-01', end: '2026-12-15', suggested: true }], meta: { month: '2026-12' } }),
    postVoid,
  } }] });
  const fixture = TestBed.createComponent(FundReleasesPage);
  fixture.detectChanges();
  await fixture.whenStable();
  fixture.detectChanges();
  const el = fixture.nativeElement as HTMLElement;
  expect(el.textContent).toContain('Ana Cruz');
  const open = Array.from(el.querySelectorAll('button')).find(button => button.textContent.trim() === 'Release funds')!;
  open.click();
  await fixture.whenStable();
  const button = (label: string) => Array.from(el.querySelectorAll<HTMLButtonElement>('[role="dialog"] button'))
    .find(item => item.textContent.trim() === label)!;
  expect(button('Confirm disbursement').disabled).toBe(true);
  button('Cancel').click();
  await fixture.whenStable();
  expect(postVoid).not.toHaveBeenCalled();
  open.click();
  await fixture.whenStable();
  const reference = el.querySelector<HTMLInputElement>('input[required]')!;
  reference.value = 'RCPT-8';
  reference.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  const source = el.querySelector<HTMLSelectElement>('[role="dialog"] select')!;
  if (kind === 'cash_advance') {
    expect(source).toBeNull();
    expect(el.textContent).toContain('COOP');
    expect(button('Confirm disbursement').disabled).toBe(false);
  } else {
    const choose = async (select: HTMLSelectElement, value: string) => {
      select.value = value;
      select.dispatchEvent(new Event('change'));
      await fixture.whenStable();
    };
    expect(el.querySelector('app-budget-subcategory')).toBeNull();
    await choose(source, 'cash_on_hand');
    const category = el.querySelector<HTMLSelectElement>('app-budget-subcategory select')!;
    expect(el.textContent).toContain('Cash on Hand Subcategory');
    expect(button('Confirm disbursement').disabled).toBe(true);
    await choose(category, 'Operational');
    expect(button('Confirm disbursement').disabled).toBe(false);
    await choose(source, 'checking');
    expect(el.textContent).toContain('Checking Subcategory');
    expect(category.value).toBe('');
    expect(category.textContent).not.toContain('Operational');
    expect(button('Confirm disbursement').disabled).toBe(true);
    await choose(category, 'Vehicle Repairs');
    expect(el.textContent).toContain('Checking · Vehicle Repairs');
  }
  button('Confirm disbursement').click();
  await fixture.whenStable();
  fixture.detectChanges();
  expect(postVoid).toHaveBeenCalledExactlyOnceWith('finance/fund-releases/request-1/release', {
    from: '2026-12-01', to: '2026-12-15', payment_reference: 'RCPT-8',
    funding_source: kind === 'loan' ? 'checking' : 'coop',
    budget_subcategory: kind === 'loan' ? 'Vehicle Repairs' : 'Cash Advance',
  });
  expect(el.textContent).toContain('Reference RCPT-8');
  expect(el.querySelector('[role="dialog"]')).toBeNull();
});
