import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { describe, expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { ProspectsPage } from './prospects.page';

describe('Prospecting search', () => {
  function render(googleReady: boolean) {
    const place = {
      id: 'test-place',
      name: 'Example Wholesale',
      website_url: 'https://example.com/',
      attributions: [],
    };
    const post = vi.fn().mockReturnValue(of([place]));
    TestBed.configureTestingModule({
      providers: [
        {
          provide: ApiService,
          useValue: {
            post,
            envelope: () =>
              of({
                data: {
                  enabled: true,
                  search_ready: false,
                  search_providers: { brave: false, google: googleReady },
                  email_ready: false,
                  prospects: [],
                },
              }),
          },
        },
      ],
    });
    const fixture = TestBed.createComponent(ProspectsPage);
    fixture.detectChanges();
    return { fixture, post, page: fixture.nativeElement as HTMLElement };
  }

  it('opens a Google Maps query without a configured key', () => {
    const { page, post } = render(false);
    const link = page.querySelector<HTMLAnchorElement>('a[href*="google.com/maps/search"]');
    expect(link).not.toBeNull();
    expect(new URL(link!.href).searchParams.get('query')).toBe(
      'Wholesale distributors in Northern Mindanao, Philippines',
    );
    expect(link?.textContent).toContain('Search free on Google Maps');
    expect(page.querySelector('details')).toBeNull();
    expect(page.textContent).not.toContain('API key');
    expect(post).not.toHaveBeenCalled();
  });

  it('keeps free search as the primary action when an in-app provider is configured', () => {
    const { page, post } = render(true);
    expect(
      page.querySelector<HTMLAnchorElement>('a[href*="google.com/maps/search"]'),
    ).not.toBeNull();
    expect(page.querySelector('details')?.open).toBe(false);
    page
      .querySelector('form')
      ?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(post).not.toHaveBeenCalled();
  });

  it('shows Google listings without populating or saving a prospect', () => {
    const { fixture, page, post } = render(true);
    const inApp = page.querySelector('details');
    inApp?.querySelector('summary')?.click();
    inApp?.querySelector('button')?.click();
    fixture.detectChanges();

    expect(post).toHaveBeenCalledExactlyOnceWith('marketing/prospects/search', {
      sector: 'Wholesale distributors',
      region: 'Northern Mindanao',
      provider: 'google',
    });
    expect(page.textContent).toContain('Example Wholesale');
    expect(page.querySelector('a[href="https://example.com/"]')).not.toBeNull();
    expect(page.querySelector('img[alt="Google Maps"]')).not.toBeNull();
    expect(page.querySelector<HTMLInputElement>('input[name="verifiedName"]')?.value).toBe('');
    expect(page.querySelector<HTMLInputElement>('input[name="verifiedUrl"]')?.value).toBe('');
  });
});
