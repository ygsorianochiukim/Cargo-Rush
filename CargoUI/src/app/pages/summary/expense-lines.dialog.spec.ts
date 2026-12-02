import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it } from 'vitest';

import { ExpenseLine, ExpenseLines } from '../../models/finance/finance.model';
import { FinanceService } from '../../services/finance/finance.service';
import { fmt } from '../../shared/format';
import { ExpenseLinesDialog } from './expense-lines.dialog';

it('shows quarter subtotals and filters transactions by their expense category', () => {
  const line = (key: string, kind: string, category: string, amount_cents: number): ExpenseLine => ({
    key, kind, category, amount_cents, source: 'sheet', date: '2026-11-20',
    description: key, truck: 'TRUCK-01', truck_id: null, paid_with: null, record_id: null,
  });
  const report: ExpenseLines = {
    range: { from: '2026-10-01', to: '2026-12-31' },
    currency: 'PHP',
    total_cents: 78_000,
    lines: [
      line('Payroll driver', 'Driver salary', 'Payroll', 15_000),
      line('Payroll helper', 'Helper salary', 'Payroll', 13_000),
      line('Subcontract record', "Owner's share", 'Subcontracted trucks', 50_000),
    ],
  };

  TestBed.configureTestingModule({
    providers: [
      provideRouter([]),
      { provide: FinanceService, useValue: { expenseLines: () => of(report) } },
    ],
  });
  const fixture = TestBed.createComponent(ExpenseLinesDialog);
  fixture.componentRef.setInput('range', report.range);
  fixture.componentRef.setInput('open', true);
  fixture.detectChanges();

  const panel: HTMLElement = fixture.nativeElement;
  const table = () => panel.querySelector('tbody')!;
  const filters = panel.querySelector('[aria-label="Expense categories for the quarter"]')!;
  const button = (label: string) => [...filters.querySelectorAll('button')]
    .find((item) => item.textContent?.includes(label))!;

  expect(panel.textContent).toContain(fmt.pesos(78_000));
  expect(button('Payroll').textContent).toContain(fmt.pesos(28_000));
  expect(table().querySelectorAll('tr')).toHaveLength(3);
  button('Payroll').click();
  fixture.detectChanges();
  expect(button('Payroll').getAttribute('aria-pressed')).toBe('true');
  expect(table().textContent).toContain('Payroll driver');
  expect(table().textContent).not.toContain('Subcontract record');
  button('All categories').click();
  fixture.detectChanges();
  expect(table().querySelectorAll('tr')).toHaveLength(3);
});
