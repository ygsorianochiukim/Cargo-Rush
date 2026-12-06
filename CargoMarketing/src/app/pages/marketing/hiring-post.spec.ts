import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, provideRouter } from '@angular/router';
import { EMPTY, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { MarketingPage } from './marketing.page';

it('posts only the checked drafts and shows each result in the list', async () => {
  const drafts = ['Driver', 'Helper', 'Office Staff'].map((role) => ({
    id: role,
    topic: role,
    has_image: true,
    content: {
      format: 'photo', hook: `Hiring ${role}`, caption: 'Join our team',
      cta: 'Message us', visual_brief: '', hiring: { position_id: role },
    },
  }));
  const post = vi.fn((path: string) => {
    const draft = drafts.find(({ id }) => path === `marketing/drafts/${id}/publish-hiring`);
    return of({ ...draft, review_status: draft?.id === 'Helper' ? 'publish_failed' : 'published' });
  });
  TestBed.configureTestingModule({
    providers: [
      provideRouter([]),
      { provide: ActivatedRoute, useValue: { snapshot: { data: { hiringOnly: true } } } },
      {
        provide: ApiService,
        useValue: {
          get: () => of({
            drafts, hiring_positions: [], hiring_visuals: {}, hiring_facebook_page: '123456789',
          }),
          blob: () => EMPTY,
          post,
        },
      },
    ],
  });
  const fixture = TestBed.createComponent(MarketingPage);
  fixture.detectChanges();
  const host = fixture.nativeElement as HTMLElement;
  const click = (label: string) => {
    const button = Array.from(host.querySelectorAll('button')).find((item) => item.textContent?.trim() === label);
    expect(button).toBeDefined();
    button!.click();
    fixture.detectChanges();
  };

  click('Post');
  const rows = host.querySelectorAll('tbody tr');
  rows[0].querySelector('input')!.click();
  rows[1].querySelector('input')!.click();
  fixture.detectChanges();
  click('Post selected');
  expect(post).not.toHaveBeenCalled();
  click('Confirm and post');
  await fixture.whenStable();
  fixture.detectChanges();

  expect(post.mock.calls.map(([path]) => path)).toEqual([
    'marketing/drafts/Driver/publish-hiring',
    'marketing/drafts/Helper/publish-hiring',
  ]);
  expect(rows[0].textContent).toContain('Published');
  expect(rows[1].textContent).toContain('Delivery unconfirmed');
  expect(rows[2].textContent).toContain('Ready to post');
  expect(host.querySelector('img')).toBeNull();
});
