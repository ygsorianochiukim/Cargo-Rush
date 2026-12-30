import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { describe, expect, it } from 'vitest';

import { Column, DataTable } from './data-table';

interface Row {
  id: string;
  name: string;
  plate: string;
}

it('resets the page when the external status filter changes', () => {
  const fixture = TestBed.createComponent(DataTable);
  fixture.componentRef.setInput('columns', columns);
  fixture.componentRef.setInput('rows', rows(12));
  fixture.componentRef.setInput('pageSize', 5);
  fixture.componentRef.setInput('filterKey', 'all');
  fixture.detectChanges();
  const root = fixture.nativeElement as HTMLElement;
  root.querySelector<HTMLButtonElement>('[aria-label="Next page"]')!.click();
  fixture.detectChanges();
  expect(root.textContent).toContain('6–10 of 12');
  fixture.componentRef.setInput('filterKey', 'assigned');
  fixture.detectChanges();
  expect(root.textContent).toContain('1–5 of 12');
});

const columns: Column<Row>[] = [
  { label: 'Name', value: (row) => row.name, sub: (row) => row.plate },
  { label: 'Status', kind: 'status', status: () => 'active' as never },
];

function rows(n: number): Row[] {
  return Array.from({ length: n }, (_, i) => ({
    id: String(i),
    name: i % 2 === 0 ? `Isuzu Elf ${i}` : `Fuso Canter ${i}`,
    plate: `ABC ${1000 + i}`,
  }));
}

function table(list: Row[] | null, inputs: Record<string, unknown> = {}) {
  const fixture = TestBed.createComponent(DataTable);

  fixture.componentRef.setInput('columns', columns);
  fixture.componentRef.setInput('rows', list);

  for (const [key, value] of Object.entries(inputs)) {
    fixture.componentRef.setInput(key, value);
  }

  fixture.detectChanges();

  const state = fixture.componentInstance as unknown as {
    term: { set(value: string): void };
    pageIndex: { set(value: number): void; (): number };
    matched(): Row[];
    page(): Row[];
    pageCount(): number;
  };
  return Object.assign(state, {
    groupHeaders: () => {
      fixture.detectChanges();
      return [...(fixture.nativeElement as HTMLElement).querySelectorAll('th[scope="rowgroup"]')];
    },
    range: () => {
      fixture.detectChanges();
      return (fixture.nativeElement as HTMLElement).querySelector('app-table-pager [aria-live]')?.textContent?.trim();
    },
  });
}

describe('searching', () => {
  it('matches on what the columns print, including the sub-line', () => {
    const t = table(rows(20));

    t.term.set('ABC 1003');
    expect(t.matched()).toHaveLength(1);

    t.term.set('fuso');
    expect(t.matched()).toHaveLength(10);
  });

  it('ignores case and surrounding space', () => {
    const t = table(rows(20));

    t.term.set('  ISUZU  ');
    expect(t.matched()).toHaveLength(10);
  });

  it('searches the status label shown in the table', () => {
    const t = table(rows(20));

    t.term.set('active');
    expect(t.matched()).toHaveLength(20);
  });

  it('returns everything when the box is empty', () => {
    const t = table(rows(20));

    t.term.set('');
    expect(t.matched()).toHaveLength(20);
  });

  it('searches nothing when the page turned it off', () => {
    const t = table(rows(20), { searchable: false });

    t.term.set('fuso');
    expect(t.matched()).toHaveLength(20);
  });
});

describe('paging', () => {
  it('keeps each cut-off together across pages and shows its heading after filtering', () => {
    const t = table(rows(6), {
      pageSize: 2,
      billingCutoff: (row: Row) => Number(row.id) % 2 === 0
        ? { start: '2026-11-16', end: '2026-11-25' }
        : { start: '2026-11-26', end: '2026-12-05' },
    });

    expect(t.page().map((row) => row.id)).toEqual(['1', '3']);
    expect(t.groupHeaders()).toHaveLength(1);
    t.pageIndex.set(1);
    expect(t.page().map((row) => row.id)).toEqual(['5', '0']);
    expect(t.groupHeaders()).toHaveLength(2);

    t.term.set('isuzu');
    expect(t.matched().map((row) => row.id)).toEqual(['0', '2', '4']);
    expect(t.groupHeaders()).toHaveLength(1);
  });

  it('shows a page of the size asked for', () => {
    const t = table(rows(20), { pageSize: 5 });

    expect(t.page()).toHaveLength(5);
    expect(t.pageCount()).toBe(4);
    expect(t.range()).toBe('1–5 of 20');
  });

  it('counts the last page from where it actually starts', () => {
    const t = table(rows(22), { pageSize: 10 });

    t.pageIndex.set(2);

    expect(t.page()).toHaveLength(2);
    expect(t.range()).toBe('21–22 of 22');
  });

  it('shows a list shorter than a page whole, on one page', () => {
    const t = table(rows(3), { pageSize: 5 });

    expect(t.page()).toHaveLength(3);
    expect(t.pageCount()).toBe(1);
    expect(t.range()).toBe('1–3 of 3');
  });

  it('pages a list of exactly one page plus one', () => {
    const t = table(rows(6), { pageSize: 5 });

    expect(t.page()).toHaveLength(5);
    expect(t.pageCount()).toBe(2);
  });

  it('never strands the reader past the end', async () => {
    const t = table(rows(30), { pageSize: 10 });

    t.pageIndex.set(2);
    expect(t.page()).toHaveLength(10);

    t.term.set('ABC 1003');
    await Promise.resolve();
    TestBed.tick();

    expect(t.pageIndex()).toBe(0);
    expect(t.page()).toHaveLength(1);
  });

  it('gives the whole list when the page turned paging off', () => {
    const t = table(rows(30), { paginated: false });

    expect(t.page()).toHaveLength(30);
  });

  it('holds still while the rows are loading', () => {
    const t = table(null);

    expect(t.matched()).toHaveLength(0);
    expect(t.pageCount()).toBe(1);
  });
});

describe('selecting rows', () => {
  it('selects and clears eligible search matches across pages', () => {
    const selected = signal(new Set(['0', '1']));
    const fixture = TestBed.createComponent(DataTable);
    fixture.componentRef.setInput('columns', columns);
    fixture.componentRef.setInput('rows', rows(10));
    fixture.componentRef.setInput('pageSize', 2);
    fixture.componentRef.setInput('rowSelection', (row: Row) =>
      row.id === '2' ? null : selected().has(row.id),
    );
    fixture.componentInstance.selectionChange.subscribe(({ rows: matches, checked }) => {
      const ids = new Set(selected());
      for (const row of matches) {
        if (checked) ids.add(row.id);
        else ids.delete(row.id);
      }
      selected.set(ids);
    });
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    const search = element.querySelector<HTMLInputElement>('app-table-search input')!;
    search.value = 'Isuzu';
    search.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    const selectAll = element.querySelector<HTMLInputElement>('thead input[type="checkbox"]')!;
    expect(element.querySelectorAll('tbody tr')).toHaveLength(2);
    expect(selectAll.indeterminate).toBe(true);

    selectAll.click();
    fixture.detectChanges();
    expect([...selected()]).toEqual(['0', '1', '4', '6', '8']);
    expect(selectAll.checked).toBe(true);
    expect(selectAll.indeterminate).toBe(false);

    selectAll.click();
    fixture.detectChanges();
    expect([...selected()]).toEqual(['1']);
    expect(selectAll.checked).toBe(false);
  });
});

describe('a date range', () => {
  interface Dated {
    id: string;
    name: string;
    when: string | null;
  }

  const datedColumns: Column<Dated>[] = [
    { label: 'Name', value: (row) => row.name },
    { label: 'When', value: (row) => row.when, date: (row) => row.when },
  ];

  const dated: Dated[] = [
    { id: '1', name: 'January fill', when: '2026-01-15' },
    { id: '2', name: 'February fill', when: '2026-02-10T09:30:00+08:00' },
    { id: '3', name: 'March fill', when: '2026-03-01' },
    { id: '4', name: 'Undated fill', when: null },
  ];

  function render(list: Dated[] | null, cols: Column[] = datedColumns) {
    const fixture = TestBed.createComponent(DataTable);

    fixture.componentRef.setInput('columns', cols);
    fixture.componentRef.setInput('rows', list);
    fixture.detectChanges();

    return {
      el: fixture.nativeElement as HTMLElement,
      t: fixture.componentInstance as unknown as {
        term: { set(value: string): void };
        from: { set(value: string): void };
        to: { set(value: string): void };
        dated(): boolean;
        ranged(): boolean;
        matched(): Dated[];
        clear(): void;
        clearDates(): void;
      },
    };
  }

  it('offers the range only when a column carries a date', () => {
    expect(render(dated).t.dated()).toBe(true);
    expect(render(dated, [{ label: 'Name', value: (row) => row.name }]).t.dated()).toBe(false);

    expect(render(dated).el.querySelectorAll('input[type="date"]')).toHaveLength(2);
  });

  it('keeps rows on or after the start', () => {
    const { t } = render(dated);

    t.from.set('2026-02-10');
    expect(t.matched().map((r) => r.id)).toEqual(['2', '3']);
  });

  it('keeps rows on or before the end', () => {
    const { t } = render(dated);

    t.to.set('2026-02-10');
    expect(t.matched().map((r) => r.id)).toEqual(['1', '2']);
  });

  it('narrows to both ends and drops rows with no date', () => {
    const { t } = render(dated);

    t.from.set('2026-01-16');
    t.to.set('2026-02-28');
    expect(t.matched().map((r) => r.id)).toEqual(['2']);
  });

  it('stacks with the search box', () => {
    const { t } = render(dated);

    t.from.set('2026-01-01');
    t.term.set('march');
    expect(t.matched().map((r) => r.id)).toEqual(['3']);
  });

  it('clears the dates on their own, or everything at once', () => {
    const { t } = render(dated);

    t.from.set('2026-03-01');
    t.term.set('fill');
    expect(t.ranged()).toBe(true);

    t.clearDates();
    expect(t.ranged()).toBe(false);
    expect(t.matched()).toHaveLength(4);

    t.to.set('2026-01-31');
    t.clear();
    expect(t.ranged()).toBe(false);
    expect(t.matched()).toHaveLength(4);
  });

  it('ignores the range when no column carries a date', () => {
    const { t } = render(dated, [{ label: 'Name', value: (row) => row.name }]);

    t.from.set('2030-01-01');
    expect(t.matched()).toHaveLength(4);
  });
});

describe('a badge in place of a value', () => {
  interface Priced {
    id: string;
    price: number | null;
    note: string | null;
  }

  const priceColumns: Column<Priced>[] = [
    {
      label: 'Price',
      value: (row) => (row.price === null ? null : `P${row.price}`),
      badge: (row) => (row.price === null ? 'Needs a zone' : null),
      sub: (row) => row.note,
    },
  ];

  function render(list: Priced[]): HTMLElement {
    const fixture = TestBed.createComponent(DataTable);

    fixture.componentRef.setInput('columns', priceColumns);
    fixture.componentRef.setInput('rows', list);
    fixture.detectChanges();

    return fixture.nativeElement as HTMLElement;
  }

  it('prints the badge and the reason under it where the value does not exist', () => {
    const text = render([{ id: '1', price: null, note: 'No zone covers 712 km.' }]).textContent ?? '';

    expect(text).toContain('Needs a zone');
    expect(text).toContain('No zone covers 712 km.');
  });

  it('prints the value where there is one', () => {
    const text = render([{ id: '1', price: 4753, note: null }]).textContent ?? '';

    expect(text).toContain('P4753');
    expect(text).not.toContain('Needs a zone');
  });
});
