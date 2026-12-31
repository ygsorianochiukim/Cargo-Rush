import { TestBed } from '@angular/core/testing';
import { expect, it, vi } from 'vitest';

import { PayrollDeductions } from './payroll-deductions';

function open(limit = 50000) {
  const fixture = TestBed.createComponent(PayrollDeductions);
  fixture.componentRef.setInput('period', '6–15 Dec 2026');
  fixture.componentRef.setInput('line', {
    name: 'Test employee', net_cents: 80000, store_deduction_cents: 5000,
    components: [{ amount_cents: 15000, scheduled_debt: true }],
    deduction_options: {
      manual: true, limit_cents: limit, mart_cents: 10000,
      items: [
        { id: 'ca', label: 'Cash advance', kind: 'cash_advance', due: '2026-12-15',
          balance_cents: 15000, interest_cents: 0, selected_cents: 15000 },
        { id: 'loan', label: 'Loan installment 1 of 4', kind: 'loan', due: '2026-12-15',
          balance_cents: 20000, interest_cents: 1500, selected_cents: 0 },
      ],
    },
  });
  const save = vi.fn();
  fixture.componentInstance.save.subscribe(save);
  fixture.detectChanges();
  const host: HTMLElement = fixture.nativeElement;
  const buttons = (label: string) => Array.from(host.querySelectorAll('button'))
    .filter(button => button.textContent.trim() === label);
  const click = (label: string, index = 0) => {
    buttons(label)[index].click();
    fixture.detectChanges();
  };
  const type = (index: number, value: string) => {
    const input = host.querySelectorAll('input')[index];
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  return { host, save, buttons, click, type };
}

it('previews principal, interest and net pay when splitting a loan and skipping an advance', () => {
  const { host, save, click, type } = open();
  click('Skip', 1);
  click('Deduct part', 2);
  type(2, '25.25');
  expect(host.textContent).toContain('Interest ₱15.00 · Principal ₱10.25');
  expect(host.textContent).toContain('₱924.75');
  click('Save deductions');
  expect(save).toHaveBeenCalledWith({ mart_cents: 5000, payments: [{ id: 'loan', amount_cents: 2525 }] });
});

it('collects all due amounts only once and can return to automatic deductions', () => {
  const { click, save } = open();
  click('Deduct all');
  click('Save deductions');
  expect(save).toHaveBeenCalledWith({ mart_cents: 10000, payments: [
    { id: 'ca', amount_cents: 15000 }, { id: 'loan', amount_cents: 20000 },
  ] });
  click('Restore automatic');
  expect(save).toHaveBeenLastCalledWith(null);
});

it('blocks over-limit and invalid amounts', () => {
  const { buttons, click, type, save } = open(20000);
  expect(buttons('Deduct all')[0].disabled).toBe(true);
  for (const value of ['0.01', '-1', '200.01', '1.234', '']) {
    type(2, value);
    click('Save deductions');
    expect(save).not.toHaveBeenCalled();
  }
});
