import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it } from 'vitest';

import { FinanceService } from '../../services/finance/finance.service';
import { IdentityService } from '../../services/identity/identity.service';
import { SubcontractorRatesDialog } from './subcontractor-rates-dialog';

it('distinguishes owners with the same name and filters trucks by the selected owner', () => {
  const first = {
    id: 'truck-1', plate: 'ABC 123', model: 'Hino', owner: 'Jun Reyes',
    owner_id: 'owner-1', owner_business_name: 'Reyes Hauling', owner_phone: '09171234567', share_bp: 1200,
  };
  const second = {
    ...first, id: 'truck-2', plate: 'DEF 456', owner_id: 'owner-2',
    owner_business_name: 'JR Trucking', owner_phone: '09179876543',
  };
  TestBed.configureTestingModule({
    providers: [
      { provide: FinanceService, useValue: { subcontractorRates: () => of([first, second]) } },
      { provide: IdentityService, useValue: { can: () => false } },
    ],
  });
  const fixture = TestBed.createComponent(SubcontractorRatesDialog);
  fixture.detectChanges();

  const dialog = fixture.nativeElement as HTMLElement;
  const picker = dialog.querySelector('select')!;
  expect(picker.textContent).toContain('Jun Reyes · Reyes Hauling · 09171234567');
  expect(picker.textContent).toContain('Jun Reyes · JR Trucking · 09179876543');
  picker.value = 'owner-2';
  picker.dispatchEvent(new Event('change'));
  fixture.detectChanges();

  const rows = dialog.querySelector('tbody')!;
  expect(rows.textContent).toContain('DEF 456');
  expect(rows.textContent).not.toContain('ABC 123');
});
