import { TestBed } from '@angular/core/testing';
import { expect, it } from 'vitest';
import { PostingActivityChart } from './posting-activity';

it('shows the change in posting volume and lets the reader inspect a chart interval', async () => {
  const fixture = TestBed.createComponent(PostingActivityChart);
  fixture.componentRef.setInput('activity', {
    current: [{ date: '2026-12-08', campaign_posts: 1, single_posts: 0, reels: 1 }],
    previous: [{ date: '2026-12-07', campaign_posts: 0, single_posts: 1, reels: 0 }],
    estimated_posts: 0,
    undated_posts: 0,
  });
  await fixture.whenStable();

  const page = fixture.nativeElement as HTMLElement;
  expect(page.textContent).toContain('Up 100%');
  const interval = page.querySelector<HTMLButtonElement>('button[aria-pressed]')!;
  interval.click();
  await fixture.whenStable();

  expect(interval.getAttribute('aria-pressed')).toBe('true');
  expect(page.querySelector('[role="status"]')?.textContent).toMatch(/2 published Dec 8.*1 published Dec 7/s);
});
