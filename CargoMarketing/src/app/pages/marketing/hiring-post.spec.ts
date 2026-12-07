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

it('archives a checked draft and restores it from Archived', async () => {
  const draft = {
    id: 'helper', topic: 'Helper', has_image: true,
    content: { format: 'photo', hook: 'Hiring Helper', caption: 'Join us', cta: '', visual_brief: '' },
  };
  let archived = false;
  const put = vi.fn((_path: string, body: { archived: boolean }) => {
    archived = body.archived;
    return of({ ...draft, archived_at: archived ? '2026-12-07T04:00:00Z' : null });
  });
  const envelope = vi.fn(() => of({
    data: archived ? [{ ...draft, archived_at: '2026-12-07T04:00:00Z' }] : [],
    meta: { page: 1, last_page: 1 },
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: ActivatedRoute, useValue: { snapshot: { data: { hiringOnly: true } } } },
    { provide: ApiService, useValue: {
      get: () => of({ drafts: [draft], hiring_positions: [], hiring_facebook_page: '123456789' }),
      blob: () => EMPTY, envelope, put,
    } },
  ] });
  const fixture = TestBed.createComponent(MarketingPage);
  const host = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const click = (label: string) => {
    [...host.querySelectorAll('button')].find((button) => button.textContent?.trim() === label)!.click();
    fixture.detectChanges();
  };

  click('Post');
  host.querySelector<HTMLInputElement>('tbody input')!.click();
  fixture.detectChanges();
  expect(host.textContent).toContain('1 selected');
  click('Archive');
  expect(put).toHaveBeenLastCalledWith('marketing/drafts/helper/hiring-archive', { archived: true });
  expect(host.textContent).toContain('0 selected');
  expect(host.querySelector('tbody tr')).toBeNull();

  click('Archived');
  expect(envelope).toHaveBeenLastCalledWith('marketing/hiring/archive', { page: 1 });
  expect(host.textContent).toContain('Hiring Helper');
  click('Restore');
  expect(put).toHaveBeenLastCalledWith('marketing/drafts/helper/hiring-archive', { archived: false });
  expect(host.textContent).toContain('No archived hiring drafts.');
  click('Post');
  expect(host.querySelector('tbody tr')?.textContent).toContain('Hiring Helper');
});
