import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';

import { ringRows, sparkPath } from '../../../../shared/dashboard/summary';
import { indexAt } from '../../../../shared/dashboard/inspection';
import { DashboardSpark, DashboardSummary } from './dashboard-summary';

it('keeps every value in the breakdown and combines long tails', () => {
  const rows = ringRows([10, 7, 5, 3, 2, 1].map(value => ({ label: String(value), value })));
  expect(rows).toHaveLength(5);
  expect(rows[4]).toMatchObject({ label: 'Other', value: 3 });
  expect(rows.reduce((sum, row) => sum + (row.percent ?? 0), 0)).toBeCloseTo(100);
});

it('omits percentages when a distribution would be misleading', () => {
  expect(ringRows([{ label: 'Zero', value: 0 }])[0].percent).toBeNull();
  expect(ringRows([{ label: 'Savings', value: 100 }, { label: 'Checking', value: -2 }])
    .every(row => row.percent === null)).toBe(true);
  expect(sparkPath([])).toBe('');
  expect(sparkPath([0])).toBe('');
  expect(sparkPath([5, 5, 5])).toBe('M0.00 32.00 L50.00 32.00 L100.00 32.00');
});

it('shows exact balances and supports a compact layout', () => {
  const fixture = TestBed.createComponent(DashboardSummary);
  for (const [name, value] of Object.entries({
    dashboard: 'test', title: 'Results', heading: 'Current funds', total: '₱100.29',
    money: true, segments: [{ label: 'Checking', value: 10029 }],
  })) fixture.componentRef.setInput(name, value);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('dd')?.textContent).toContain('₱100.29');
  const select = page.querySelector('select')!;
  select.value = 'compact';
  select.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  expect(page.querySelector('.dash-grid')?.getAttribute('data-layout')).toBe('compact');
});

it('chooses the closest line point or the containing bar, including both edges', () => {
  const element = document.createElement('div');
  element.getBoundingClientRect = () => new DOMRect(20, 0, 100, 100);
  const pointer = (clientX: number) => ({ currentTarget: element, clientX }) as unknown as PointerEvent;
  expect(indexAt(pointer(0), 4)).toBe(0);
  expect(indexAt(pointer(40), 4)).toBe(1);
  expect(indexAt(pointer(40), 4, true)).toBe(0);
  expect(indexAt(pointer(120), 4, true)).toBe(3);
  expect(indexAt(pointer(125), 4)).toBe(3);
  expect(indexAt(pointer(50), 1)).toBe(0);
});

it('shows the date and exact amount on hover and clears the preview on leave', () => {
  const fixture = TestBed.createComponent(DashboardSpark);
  fixture.componentRef.setInput('label', 'Income');
  fixture.componentRef.setInput('money', true);
  fixture.componentRef.setInput('periods', ['Jan 2026', 'Feb 2026']);
  fixture.componentRef.setInput('values', [0, -135]);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const range = page.querySelector('input')!;
  range.getBoundingClientRect = () => new DOMRect(0, 0, 100, 64);
  for (const [x, date, amount] of [[0, 'Jan 2026', '₱0.00'], [100, 'Feb 2026', '-₱1.35']] as const) {
    range.dispatchEvent(new MouseEvent('pointermove', { clientX: x }));
    fixture.detectChanges();
    expect(page.querySelector('[role=tooltip]')?.textContent).toContain(date);
    expect(page.querySelector('[role=tooltip]')?.textContent).toContain(amount);
  }
  range.dispatchEvent(new MouseEvent('pointerleave'));
  fixture.detectChanges();
  expect(page.querySelector('[role=tooltip]')).toBeNull();
});
