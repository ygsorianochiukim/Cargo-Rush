import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { PaymentSourceService } from '../../services/accounting/payment-source.service';
import { DeliveryService } from '../../services/delivery/delivery.service';
import { IdentityService } from '../../services/identity/identity.service';
import { DeliveryLogsPage } from './delivery-logs.page';

it('saves a toll in cents and allows a receipt to be added later', () => {
  const log = {
    id: 'log1', status: 'delivered', reference: 'TR-1', helper_names: [],
    delivered_at: '2026-12-01T12:00:00Z', fuel_litres: null, toll_cents: null,
  };
  const saveToll = vi.fn((id: string, cents: number, receipt: string | null) =>
    of({ ...log, id, toll_cents: cents, toll_receipt_no: receipt }));
  TestBed.configureTestingModule({ providers: [
    { provide: DeliveryService, useValue: { list: () => of({ data: [log] }), fuelHistory: () => of([]), saveToll } },
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'trips.manage' } },
    { provide: PaymentSourceService, useValue: {} },
  ] });
  const fixture = TestBed.createComponent(DeliveryLogsPage);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  page.querySelector<HTMLButtonElement>('[aria-label="Open delivery log"]')!.click();
  fixture.detectChanges();
  expect(page.textContent).not.toContain('Demurrage hours');
  expect(page.textContent).not.toContain('Number of drops');
  expect(page.textContent).not.toContain('Stripping');
  expect(page.textContent).not.toContain('Dispatch slip number');
  const enter = (name: string, value: string) => {
    const input = page.querySelector<HTMLInputElement>(`[formControlName="${name}"]`)!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    input.form!.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
    fixture.detectChanges();
  };
  enter('amount', '125.50');
  expect(saveToll).toHaveBeenCalledWith('log1', 12550, null);
  enter('receipt', ' 00123 ');
  expect(saveToll).toHaveBeenLastCalledWith('log1', 12550, '00123');
  expect(page.textContent).toContain('Toll updated.');
});

it('saves a Safe Express dispatch slip as text and reloads it on reopen', () => {
  const log = {
    id: 'safe1', status: 'assigned', customer: 'Safe Express', reference: 'TR-2',
    helper_names: [], fuel_litres: null, dispatch_slip_number: null,
  };
  const saveDispatchSlip = vi.fn((id: string, slip: string) => of({ ...log, id, dispatch_slip_number: slip }));
  TestBed.configureTestingModule({ providers: [
    { provide: DeliveryService, useValue: { list: () => of({ data: [log] }), fuelHistory: () => of([]), saveDispatchSlip } },
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'trips.manage' } },
    { provide: PaymentSourceService, useValue: {} },
  ] });
  const fixture = TestBed.createComponent(DeliveryLogsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const open = () => page.querySelector<HTMLButtonElement>('[aria-label="Open delivery log"]')!.click();
  const button = (label: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label)!;
  open();
  fixture.detectChanges();
  const input = page.querySelector<HTMLInputElement>('input[maxlength="60"]')!;
  input.value = ' 0017-SE ';
  input.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  button('Save dispatch slip number').click();
  fixture.detectChanges();
  expect(saveDispatchSlip).toHaveBeenCalledWith('safe1', '0017-SE');
  button('Close').click();
  fixture.detectChanges();
  open();
  fixture.detectChanges();
  expect(page.querySelector<HTMLInputElement>('input[maxlength="60"]')!.value).toBe('0017-SE');
});

it('validates Safeexpress drops and reopens the saved count', () => {
  const log = {
    id: 'safe1', status: 'delivered', customer: 'Safeexpress', reference: 'TR-2',
    helper_names: [], drop_count: null, fuel_litres: null,
  };
  const saveDrops = vi.fn((_id: string, count: number | null) => of({ ...log, drop_count: count }));
  TestBed.configureTestingModule({ providers: [
    { provide: DeliveryService, useValue: { list: () => of({ data: [log] }), fuelHistory: () => of([]), saveDrops } },
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'trips.manage' } },
    { provide: PaymentSourceService, useValue: {} },
  ] });
  const fixture = TestBed.createComponent(DeliveryLogsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const open = () => page.querySelector<HTMLButtonElement>('[aria-label="Open delivery log"]')!.click();
  const button = (label: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label)!;
  open();
  fixture.detectChanges();
  const input = () => button('Save number of drops').closest('section')!.querySelector('input')!;
  const enter = (value: string) => {
    input().value = value;
    input().dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  expect(input().value).toBe('');
  enter('3.5');
  expect(button('Save number of drops').disabled).toBe(true);
  enter('5');
  button('Save number of drops').click();
  fixture.detectChanges();
  expect(saveDrops).toHaveBeenCalledWith('safe1', 5);
  button('Close').click();
  fixture.detectChanges();
  open();
  fixture.detectChanges();
  expect(input().value).toBe('5');
  enter('');
  button('Save number of drops').click();
  expect(saveDrops).toHaveBeenLastCalledWith('safe1', null);
});

it('validates stripping, calculates the total in cents, reopens it and clears both fields', () => {
  const log = {
    id: 'safe1', status: 'delivered', customer: 'Safe Express', reference: 'TR-2',
    helper_names: [], stripping_box_count: null, stripping_rate_cents: null, fuel_litres: null,
  };
  const saveStripping = vi.fn((_id: string, boxes: number | null, cents: number | null) =>
    of({ ...log, stripping_box_count: boxes, stripping_rate_cents: cents }));
  TestBed.configureTestingModule({ providers: [
    { provide: DeliveryService, useValue: { list: () => of({ data: [log] }), fuelHistory: () => of([]), saveStripping } },
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'trips.manage' } },
    { provide: PaymentSourceService, useValue: {} },
  ] });
  const fixture = TestBed.createComponent(DeliveryLogsPage);
  const page = fixture.nativeElement as HTMLElement;
  fixture.detectChanges();
  const input = (name: string) => page.querySelector<HTMLInputElement>(`[formControlName="${name}"]`)!;
  const button = (label: string) => Array.from(page.querySelectorAll('button')).find(b => b.textContent.trim() === label)!;
  const click = (element: HTMLElement) => { element.click(); fixture.detectChanges(); };
  const open = () => click(page.querySelector<HTMLButtonElement>('[aria-label="Open delivery log"]')!);
  const enter = (name: string, value: string) => {
    input(name).value = value;
    input(name).dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  open();
  expect(input('boxes')).toBeNull();
  click(input('enabled'));
  expect(button('Save stripping').disabled).toBe(true);
  enter('boxes', '3.5');
  enter('rate', '12.55');
  expect(button('Save stripping').disabled).toBe(true);
  enter('boxes', '3');
  enter('rate', '12.555');
  expect(button('Save stripping').disabled).toBe(true);
  enter('rate', '12.55');
  expect(page.textContent).toContain('₱37.65');
  click(button('Save stripping'));
  expect(saveStripping).toHaveBeenCalledWith('safe1', 3, 1255);
  click(button('Close'));
  open();
  expect(input('enabled').checked).toBe(true);
  expect(input('boxes').value).toBe('3');
  expect(input('rate').value).toBe('12.55');
  click(input('enabled'));
  expect(input('rate')).toBeNull();
  click(button('Remove stripping'));
  expect(saveStripping).toHaveBeenLastCalledWith('safe1', null, null);
  expect(page.textContent).toContain('Stripping removed.');
});

it('opens existing Safeexpress demurrage in hours and saves fractional hours as minutes', () => {
  const log = {
    id: 'safe1', status: 'delivered', customer: 'Safeexpress', reference: 'TR-2',
    helper_names: [], demurrage_minutes: 75, fuel_litres: null,
  };
  const saveDemurrage = vi.fn((_id: string, minutes: number | null) => of({ ...log, demurrage_minutes: minutes }));
  TestBed.configureTestingModule({ providers: [
    { provide: DeliveryService, useValue: { list: () => of({ data: [log] }), fuelHistory: () => of([]), saveDemurrage } },
    { provide: IdentityService, useValue: { can: (permission: string) => permission === 'trips.manage' } },
    { provide: PaymentSourceService, useValue: {} },
  ] });
  const fixture = TestBed.createComponent(DeliveryLogsPage);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  page.querySelector<HTMLButtonElement>('[aria-label="Open delivery log"]')!.click();
  fixture.detectChanges();
  const save = Array.from(page.querySelectorAll('button')).find(button => button.textContent.includes('Save demurrage hours'))!;
  const input = save.closest('section')!.querySelector('input')!;
  expect(input.value).toBe('1.25');
  input.value = '2.5';
  input.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  save.click();
  fixture.detectChanges();
  expect(saveDemurrage).toHaveBeenCalledWith('safe1', 150);
  expect(input.value).toBe('2.5');
});
