import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { describe, expect, it, vi } from 'vitest';

import { environment } from '../../../environments/environment';
import { DashboardPage } from './dashboard.page';

describe('Marketing dashboard', () => {
  const api = `${environment.apiUrl}/api/v1/marketing`;
  const overview = {
    plans: 3,
    single_drafts: 2,
    scheduled_posts: 1,
    published_posts: 10,
    recent_plans: [],
  };
  const performance = {
    days: 30,
    lead_total: 12,
    previous_lead_total: 8,
    stages: [{ key: 'won', total: 2 }],
    sources: [{ key: 'website', total: 12 }],
    daily: [{ date: '2026-06-08', leads: 12, views: 50 }],
    website: { received_data: true, views: 50 },
  };

  function setup() {
    vi.useFakeTimers();
    const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])],
    });
    const fixture = TestBed.createComponent(DashboardPage);
    fixture.detectChanges();
    vi.advanceTimersByTime(0);
    const http = TestBed.inject(HttpTestingController);
    const page: HTMLElement = fixture.nativeElement;
    const click = (label: string) =>
      Array.from(page.querySelectorAll('button'))
        .find((button) => button.textContent?.trim() === label)!
        .click();
    return {
      http,
      page,
      click,
      render: () => fixture.detectChanges(),
      dispose: () => {
        fixture.destroy();
        visibility.mockRestore();
        vi.useRealTimers();
        http.verify();
      },
    };
  }

  it('keeps analytics usable when the campaign overview fails and recovers on refresh', () => {
    const { http, page, click, render, dispose } = setup();
    try {
      http.expectOne(`${api}/overview`).flush(null, { status: 500, statusText: 'Server error' });
      http.expectOne(`${api}/analytics?days=30`).flush({ data: performance });
      render();
      expect(page.textContent).toContain('Campaign and publishing data could not be loaded');
      expect(page.textContent).toContain('Leads received');
      expect(page.querySelector('.dash-split')?.textContent).toContain('Website forms');
      expect(page.querySelector('.dash-tiles')?.textContent).toContain('16.7%');
      expect(page.querySelector('a[href*="days=30"]')?.textContent).toContain('12');

      click('7 days');
      render();
      vi.advanceTimersByTime(0);
      http.expectOne(`${api}/analytics?days=7`).flush({ data: { ...performance, days: 7 } });
      render();
      expect(page.querySelector('button[aria-pressed="true"]')?.textContent).toContain('7 days');

      click('Refresh now');
      http.expectOne(`${api}/overview`).flush({ data: overview });
      http.expectOne(`${api}/analytics?days=7`).flush({ data: { ...performance, days: 7 } });
      render();
      expect(page.textContent).toContain('Recent campaign plans');
      expect(page.textContent).not.toContain('Campaign and publishing data could not be loaded');
    } finally {
      dispose();
    }
  });

  it('keeps publishing data visible when analytics fails and distinguishes an empty range', () => {
    const { http, page, click, render, dispose } = setup();
    try {
      http.expectOne(`${api}/overview`).flush({ data: overview });
      http
        .expectOne(`${api}/analytics?days=30`)
        .flush(null, { status: 503, statusText: 'Unavailable' });
      render();
      expect(page.textContent).toContain('Activity data could not be loaded');
      expect(page.textContent).toContain('Content and publishing');

      click('Refresh now');
      http.expectOne(`${api}/overview`).flush({ data: overview });
      http.expectOne(`${api}/analytics?days=30`).flush({
        data: {
          ...performance,
          lead_total: 0,
          stages: [],
          sources: [],
          daily: [{ date: '2026-06-08', leads: 0, views: 0 }],
        },
      });
      render();
      expect(page.textContent).toContain('No leads were received in this period.');
      expect(page.textContent).not.toContain('Activity data could not be loaded');
    } finally {
      dispose();
    }
  });
});
