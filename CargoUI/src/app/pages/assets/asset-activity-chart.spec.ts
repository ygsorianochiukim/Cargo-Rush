import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';

import { AssetActivityChart } from './asset-activity-chart';

it('shows the recorded count for each month and lets the user inspect its movements', () => {
  const fixture = TestBed.createComponent(AssetActivityChart);
  fixture.componentRef.setInput('activity', [
    { date: '2026-01-03', issued: 5, transferred: 0, returned: 0 },
    { date: '2026-01-04', issued: 2, transferred: 1, returned: 1 },
    { date: '2026-03-02', issued: 1, transferred: 3, returned: 2 },
  ]);
  fixture.detectChanges();

  const chart: HTMLElement = fixture.nativeElement;
  const periods = chart.querySelectorAll('button');
  const summary = () => Array.from(chart.querySelectorAll('dd'), (count) => count.textContent?.trim());

  expect(periods).toHaveLength(3);
  expect(periods[0].getAttribute('aria-label')).toContain('Issued 7, Transferred 1, Returned 1');
  expect(periods[1].getAttribute('aria-label')).toContain('Issued 0, Transferred 0, Returned 0');
  expect(summary()).toEqual(['8', '4', '3']);

  periods[2].click();
  fixture.detectChanges();
  expect(summary()).toEqual(['1', '3', '2']);

  fixture.componentRef.setInput('activity', []);
  fixture.detectChanges();
  expect(chart.querySelector('button')).toBeNull();
  expect(chart.textContent).toContain('No asset movements match these filters.');
});
