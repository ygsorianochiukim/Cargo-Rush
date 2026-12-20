import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';
import { FinanceService } from '../../services/finance/finance.service';
import { PayablesHistory } from './payables-history';

it('shows net payments and filters by category, source and month', async () => {
  const payment = { date: '2026-12-20', status: 'Paid', currency: 'PHP', amount_cents: 50000 };
  const payablesHistory = vi.fn(() => of([
    { ...payment, id: '1', category: 'Payroll', reference: 'CP-1', source: 'Cash on Hand' },
    { ...payment, id: '2', category: 'Expense', reference: 'CV-1', source: 'Checking', document_id: 'payment-2' },
    { ...payment, id: '3', category: 'Expense', reference: 'CV-1', source: 'Checking', status: 'Reversal', amount_cents: -50000 },
  ]));
  const downloadSettlement = vi.fn(() => of({}));
  TestBed.configureTestingModule({ providers: [{ provide: FinanceService, useValue: { payablesHistory, downloadSettlement } }] });
  const fixture = TestBed.createComponent(PayablesHistory);
  fixture.detectChanges();
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('tbody')?.textContent).toContain('CP-1');
  expect(page.querySelector('tbody')?.textContent).toContain('Reversal');
  const downloads = page.querySelectorAll<HTMLButtonElement>('tbody button');
  expect(downloads).toHaveLength(1);
  downloads[0].click();
  expect(downloadSettlement).toHaveBeenCalledExactlyOnceWith('payment-2');
  const [category, source] = page.querySelectorAll('select');
  category.value = 'Payroll';
  category.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(page.querySelectorAll('tbody tr')).toHaveLength(1);
  source.value = 'Checking';
  source.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(page.textContent).toContain('No matching payments');
  const month = page.querySelector<HTMLInputElement>('input[type=month]')!;
  month.value = '2026-09';
  month.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(payablesHistory).toHaveBeenLastCalledWith('2026-09');
  expect(page.querySelectorAll('tbody tr')).toHaveLength(3);
  const search = page.querySelector<HTMLInputElement>('input[type=search]')!;
  search.value = 'reversal';
  search.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.querySelectorAll('tbody tr')).toHaveLength(1);
  expect(page.querySelector('strong.cr-num')?.textContent).toContain('-500.00');
  page.querySelector('summary')!.click();
  expect(page.querySelector('details')?.open).toBe(true);
});
