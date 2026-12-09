import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';
import { MarketingDailyTrend } from './marketing-daily-trend';

it('shows website traffic when lead counts are zero and keeps the lead series selectable', async () => {
  const fixture = TestBed.createComponent(MarketingDailyTrend);
  fixture.componentRef.setInput('websiteTracked', true);
  fixture.componentRef.setInput('rows', [
    { date: '2026-12-08', leads: 0, views: 4 },
    { date: '2026-12-09', leads: 0, views: 2 },
  ]);
  await fixture.whenStable();

  const page = fixture.nativeElement as HTMLElement;
  expect(page.querySelector('button[aria-pressed="true"]')?.textContent?.trim()).toBe('Page views');
  expect(page.querySelector('.trend-readout strong')?.textContent).toBe('4');
  const slider = page.querySelector<HTMLInputElement>('input[type="range"]')!;
  slider.value = '1';
  slider.dispatchEvent(new Event('input', { bubbles: true }));
  await fixture.whenStable();
  expect(slider.getAttribute('aria-valuetext')).toBe('Dec 9, 2026, 2 Page views');

  Array.from(page.querySelectorAll('button'))
    .find((button) => button.textContent?.trim() === 'Leads')!
    .click();
  await fixture.whenStable();
  expect(page.textContent).toContain('No leads were received in this period.');
});
