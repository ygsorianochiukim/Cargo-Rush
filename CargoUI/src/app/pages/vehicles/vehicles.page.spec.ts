import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { DriverService } from '../../services/driver/driver.service';
import { IdentityService } from '../../services/identity/identity.service';
import { RateCardService } from '../../services/pricing/pricing.service';
import { TruckerService } from '../../services/trucker/trucker.service';
import { VehicleService } from '../../services/vehicle/vehicle.service';
import { RecordDialog } from '../../shared/record-dialog';
import { VehiclesPage } from './vehicles.page';

it('offers a newly added owner when creating or editing a vehicle', async () => {
  const owner = { id: 'new-owner', name: 'Ana Reyes', business_name: 'Reyes Hauling', phone: '09171234567',
    login_username: 'areyes', default_password: 'Cargorush@2026',
    trip_ticket_email: 'tickets@example.com', trip_ticket_cc_email: 'dispatch@example.com',
    billing_email: 'billing@example.com', billing_cc_email: 'accounting@example.com' };
  const vehicle = { id: 'truck', plate: 'NCR 4412', model: 'Isuzu', arrangement: 'owned', status: 'available',
    capacity_kg: 4000, registration_no: 'LTO-4412', odometer_km: 120000, next_service_km: 0, km_to_service: -120000,
    truck_category_id: 'old-type', truck_size_id: 'old-size' };
  const vehicleUpdate = vi.fn(() => of(vehicle));
  const empty = () => of({ data: [] });
  TestBed.configureTestingModule({ providers: [
    { provide: VehicleService, useValue: { list: () => of({ data: [vehicle] }), owners: empty, update: vehicleUpdate } },
    { provide: IdentityService, useValue: { can: () => true } },
    { provide: RateCardService, useValue: {
      truckCategories: () => of({ data: [
        { id: 'flatbed', name: 'Flatbed', status: 'active' }, { id: 'old-type', name: 'Old type', status: 'inactive' },
      ] }),
      truckSizes: () => of({ data: [
        { id: 'trailer', name: 'Trailer', cbm: 60, status: 'active' }, { id: 'old-size', name: 'Old size', cbm: 18, status: 'inactive' },
      ] }),
    } },
    { provide: DriverService, useValue: { options: empty } },
    { provide: TruckerService, useValue: { createOwner: () => of(owner) } },
  ] });
  const fixture = TestBed.createComponent(VehiclesPage);
  const dialog = TestBed.inject(RecordDialog);
  const click = (label: string) => {
    const node = [...fixture.nativeElement.querySelectorAll('button') as NodeListOf<HTMLButtonElement>]
      .find((button) => button.textContent?.trim() === label);
    expect(node).toBeDefined();
    node!.click();
    fixture.detectChanges();
  };

  fixture.detectChanges();
  click('Owners');
  click('Add owner');
  dialog.spec()!.save(owner).subscribe((saved) => dialog.announceSaved(saved));
  fixture.detectChanges();
  expect(fixture.nativeElement.querySelector('table').textContent).toContain(owner.name);
  const notice = fixture.nativeElement.querySelector('app-owner-login-notice [role="status"]');
  expect(notice.textContent).toContain('areyes');
  expect(notice.textContent).toContain('Cargorush@2026');

  click('Edit owner');
  expect(dialog.spec()!.toForm?.(dialog.record())).toMatchObject({
    trip_ticket_email: 'tickets@example.com',
    trip_ticket_cc_email: 'dispatch@example.com',
    billing_email: 'billing@example.com',
    billing_cc_email: 'accounting@example.com',
  });

  click('Vehicles');
  expect(fixture.nativeElement.textContent).toContain('Not scheduled');
  for (const form of ['New vehicle', 'Edit']) {
    click(form);
    const field = dialog.spec()!.fields.find((item) => item.key === 'owner_trucker_id');
    expect(field?.options?.('')).toContainEqual({ value: owner.id, label: 'Ana Reyes · Reyes Hauling · 09171234567' });
  }
  const spec = dialog.spec()!;
  const profile = { truck_size_id: 'chilled-22', truck_category_id: 'reefer' };
  const chillerValues = spec.toForm!({ ...vehicle, chiller_profile: profile });
  expect(spec.toPayload(chillerValues)).toMatchObject({ truck_size_id: 'old-size', chiller_profile: profile });
  expect(chillerValues['multiple_categories']).toBe(true);
  const single = { ...chillerValues, multiple_categories: false };
  for (const key of ['chiller_category', 'chiller_size']) {
    const field = spec.fields.find(item => item.key === key)!;
    expect(field.showWhen?.(single, true)).toBe(false);
    expect(field.showWhen?.(chillerValues, true)).toBe(true);
    expect(field.required).toBe(true);
  }
  expect(spec.toPayload(single)).toMatchObject({ truck_size_id: 'old-size', chiller_profile: null });
  for (const [key, active, archived] of [
    ['truck_category_id', 'flatbed', 'old-type'], ['truck_size_id', 'trailer', 'old-size'],
  ]) {
    const options = spec.fields.find((field) => field.key === key)?.options;
    expect(options?.('').map(({ value }) => value)).toEqual([active]);
    expect(options?.(archived).map(({ value }) => value)).toEqual([active, archived]);
  }
  spec.save(spec.toPayload({ ...spec.toForm?.(vehicle), owner_trucker_id: owner.id }), vehicle.id).subscribe();
  expect(spec.toForm?.(vehicle)['next_service_km']).toBe('');
  expect(vehicleUpdate).toHaveBeenCalledWith(vehicle.id, expect.objectContaining({
    plate: vehicle.plate,
    next_service_km: 0,
    owner_trucker_id: owner.id,
    truck_category_id: 'old-type',
    truck_size_id: 'old-size',
  }));
});
