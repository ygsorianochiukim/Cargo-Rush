import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { AssetService } from '../../services/asset/asset.service';
import { IdentityService } from '../../services/identity/identity.service';
import { AssetReassignmentPage } from './asset-reassignment.page';

it('requests one page of movements and resets to page one when the filters or size change', async () => {
  const log = vi.fn(({ page }: { page: number }) => of({
    total: 101, activity: [],
    rows: [{ id: 'm' + page, asset_name: 'Radio ' + page, turned_over_on: '2026-09-10', status: 'assigned' }],
  }));
  TestBed.configureTestingModule({ providers: [
    { provide: AssetService, useValue: { log, custodians: () => of([]) } },
    { provide: IdentityService, useValue: { has: () => false } },
  ] });
  const fixture = TestBed.createComponent(AssetReassignmentPage);
  const root = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  await fixture.whenStable();
  const next = async () => {
    root.querySelector<HTMLButtonElement>('[aria-label="Next page"]')!.click();
    await fixture.whenStable();
  };
  await next();
  expect(log).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, per_page: 5 }));
  expect(root.textContent).toContain('Radio 2');
  const select = root.querySelector<HTMLSelectElement>('app-table-pager select')!;
  select.value = '10';
  select.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(log).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, per_page: 10 }));
  await next();
  const date = root.querySelector<HTMLInputElement>('input[type="date"]')!;
  date.value = '2026-09-01';
  date.dispatchEvent(new Event('change'));
  await fixture.whenStable();
  expect(log).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, per_page: 10, from: date.value }));
});
