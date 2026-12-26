import { TestBed } from '@angular/core/testing';
import { firstValueFrom, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { allPages, pagedOptions } from './all-pages';

it.each([26, 101])('keeps the last choice in a directory of %i rows', (total) => {
  const data = Array.from({ length: total }, (_, i) => ({ id: String(i + 1) }));
  const options = TestBed.runInInjectionContext(() => pagedOptions(
    ({ page, per_page }) => of({
      data: data.slice((page - 1) * per_page, page * per_page),
      meta: { page, per_page, total },
    }),
    (row) => 'Vehicle ' + row.id,
  ));
  expect(options()).toHaveLength(total);
  expect(options().at(-1)).toEqual({ value: String(total), label: 'Vehicle ' + total });
});

it('uses API pagination metadata to load every page without reusing rows between subscriptions', async () => {
  const load = vi.fn(({ page }: { page: number; per_page: number }) =>
    of({ data: [page], meta: { page, per_page: 1, total: 3 } }),
  );
  const rows = allPages(load);

  expect(await firstValueFrom(rows)).toEqual([1, 2, 3]);
  expect(load.mock.calls.map(([query]) => query.page)).toEqual([1, 2, 3]);
  expect(await firstValueFrom(rows)).toEqual([1, 2, 3]);
});
