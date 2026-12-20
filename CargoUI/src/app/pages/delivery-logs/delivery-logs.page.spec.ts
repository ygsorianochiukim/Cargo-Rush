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
