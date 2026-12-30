import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { AssetService } from '../../services/asset/asset.service';
import { ExpenseService } from '../../services/expense/expense.service';
import { IdentityService } from '../../services/identity/identity.service';
import { RateCardService } from '../../services/pricing/pricing.service';
import { SupplierService } from '../../services/supplier/supplier.service';
import { TripService } from '../../services/trip/trip.service';
import { CategoriesCard } from './categories-card';

it('adds, archives, and restores trip categories from the shared category tabs', () => {
  const names = new Map([['Dry goods', false], ['Stock transfer', false]]);
  const categoryCatalog = vi.fn(() => of([...names].map(([name, archived]) => ({ name, archived }))));
  categoryCatalog.mockImplementationOnce(() => throwError(() => new Error('Unavailable')));
  const addCategory = vi.fn((name: string) => {
    names.set(name, false);
    return of({ name });
  });
  const setCategoryArchived = vi.fn((name: string, archived: boolean) => {
    names.set(name, archived);
    return of({ name, archived });
  });
  TestBed.configureTestingModule({
    providers: [
      { provide: AssetService, useValue: { categories: () => of([]) } },
      { provide: ExpenseService, useValue: { categories: () => of([]) } },
      { provide: SupplierService, useValue: { categories: () => of([]) } },
      { provide: TripService, useValue: { categoryCatalog, addCategory, setCategoryArchived } },
      { provide: RateCardService, useValue: {} },
      { provide: IdentityService, useValue: { has: () => true } },
    ],
  });

  const fixture = TestBed.createComponent(CategoriesCard);
  fixture.detectChanges();
  const panel: HTMLElement = fixture.nativeElement;
  const tabs = [...panel.querySelectorAll<HTMLButtonElement>('[role="tab"]')];
  expect(tabs.map((tab) => tab.textContent?.trim())).toEqual([
    'Supplier categories', 'Expense categories', 'Asset categories', 'Trip categories',
    'Truck categories', 'Truck sizes', 'Budget Categories',
  ]);
  tabs[3].click();
  fixture.detectChanges();
  expect(panel.querySelector('[role="alert"]')?.textContent).toContain('Could not load trip categories');
  expect(panel.textContent).not.toContain('No categories yet');
  panel.querySelector<HTMLButtonElement>('[role="alert"] button')!.click();
  fixture.detectChanges();
  expect(panel.textContent).toContain('Dry goods');
  expect(panel.textContent).toContain('Stock transfer');

  const input = panel.querySelector<HTMLInputElement>('input')!;
  input.value = 'Returns';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  panel.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  fixture.detectChanges();

  expect(addCategory).toHaveBeenCalledWith('Returns');
  expect(panel.querySelector('ul')?.textContent).toContain('Returns');

  panel.querySelector<HTMLButtonElement>('[aria-label="Archive Returns"]')!.click();
  fixture.detectChanges();
  expect(setCategoryArchived).toHaveBeenCalledWith('Returns', true);
  expect(panel.querySelector('ul')?.textContent).not.toContain('Returns');

  panel.querySelector<HTMLButtonElement>('button[aria-pressed="false"]')!.click();
  fixture.detectChanges();
  panel.querySelector<HTMLButtonElement>('[aria-label="Restore Returns"]')!.click();
  fixture.detectChanges();
  expect(setCategoryArchived).toHaveBeenCalledWith('Returns', false);
  expect(panel.textContent).toContain('No archived categories.');
  panel.querySelector<HTMLButtonElement>('button[aria-pressed="true"]')!.click();
  fixture.detectChanges();
  expect(panel.querySelector('ul')?.textContent).toContain('Returns');
});

it('manages truck categories and capacities from the shared catalog', () => {
  let category = { id: 'reefer', name: 'Reefer', status: 'active' };
  let size = { id: 'ten', name: '10 Wheeler', cbm: 54, status: 'active' };
  const createCategory = vi.fn((changes: { name: string }) => of({ ...category, ...changes }));
  const createSize = vi.fn((changes: { name: string; cbm: number }) => of({ ...size, ...changes }));
  const updateCategory = vi.fn((_id: string, changes: Partial<typeof category>) => of(category = { ...category, ...changes }));
  const updateSize = vi.fn((_id: string, changes: Partial<typeof size>) => of(size = { ...size, ...changes }));
  TestBed.configureTestingModule({ providers: [
    { provide: AssetService, useValue: {} },
    { provide: ExpenseService, useValue: {} },
    { provide: SupplierService, useValue: {} },
    { provide: TripService, useValue: {} },
    { provide: IdentityService, useValue: { has: (permission: string) => permission === 'pricing.manage' } },
    { provide: RateCardService, useValue: {
      truckCategories: () => of({ data: [category] }), truckSizes: () => of({ data: [size] }),
      createCategory, createSize, updateCategory, updateSize,
    } },
  ] });
  const fixture = TestBed.createComponent(CategoriesCard);
  fixture.detectChanges();
  const panel: HTMLElement = fixture.nativeElement;
  const enter = (selector: string, value: string) => {
    const input = panel.querySelector<HTMLInputElement>(selector)!;
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    fixture.detectChanges();
  };
  const click = (label: string) => {
    [...panel.querySelectorAll('button')].find((button) =>
      button.getAttribute('aria-label') === label || button.textContent?.trim() === label,
    )!.click();
    fixture.detectChanges();
  };
  const submit = () => {
    panel.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    fixture.detectChanges();
  };

  enter('input[type="text"]', 'Curtainside');
  submit();
  expect(createCategory).toHaveBeenCalledWith({ name: 'Curtainside' });
  click('Archive Reefer');
  expect(updateCategory).toHaveBeenCalledWith('reefer', { status: 'inactive' });
  click('Show archived categories');
  click('Restore Reefer');
  expect(updateCategory).toHaveBeenLastCalledWith('reefer', { status: 'active' });

  click('Truck sizes');
  expect(panel.querySelector('ul')?.textContent).toContain('54 CBM');
  enter('input[type="text"]', 'Trailer');
  submit();
  expect(createSize).not.toHaveBeenCalled();
  enter('[aria-label="Capacity (CBM)"]', '60');
  submit();
  expect(createSize).toHaveBeenCalledWith({ name: 'Trailer', cbm: 60 });
  click('Edit 10 Wheeler');
  enter('[aria-label="Capacity (CBM) for 10 Wheeler"]', '56');
  click('Save');
  expect(updateSize).toHaveBeenCalledWith('ten', { name: '10 Wheeler', cbm: 56 });
  expect(panel.querySelector('ul')?.textContent).toContain('56 CBM');
});
