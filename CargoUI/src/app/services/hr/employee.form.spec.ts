import { TestBed } from '@angular/core/testing';
import { FormControlName } from '@angular/forms';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { Employee } from '../../models/hr/hr.model';
import { RecordDialog } from '../../shared/record-dialog';
import { RecordForm } from '../../shared/record-form';
import { AccessService } from '../identity/access.service';
import { employeeSpec } from './employee.form';
import { EmployeeService } from './employee.service';

function mount(record?: Employee) {
  const save = vi.fn((_payload: FormData, _id?: string) => of({ id: record?.id ?? 'new-driver' }));
  TestBed.configureTestingModule({
    providers: [
      { provide: EmployeeService, useValue: { save } },
      {
        provide: AccessService,
        useValue: {
          positions: () => of({ data: [
            { id: 'office', key: 'office-staff', name: 'Office staff', drives: false },
            { id: 'driver', key: 'driver', name: 'Driver', drives: true },
            { id: 'helper', key: 'helper', name: 'Helper', drives: true },
            { id: 'dispatch', key: 'dispatch', name: 'Dispatcher', drives: false },
          ] }),
        },
      },
    ],
  });
  const fixture = TestBed.createComponent(RecordForm);
  const dialog = TestBed.inject(RecordDialog);
  const spec = TestBed.runInInjectionContext(employeeSpec);
  if (record) dialog.edit(spec, record);
  else dialog.create(spec);
  fixture.detectChanges();

  const panel: HTMLElement = fixture.nativeElement;
  const inputFor = (name: string): HTMLInputElement | HTMLSelectElement =>
    fixture.debugElement.queryAll(By.directive(FormControlName))
      .find((element) => element.injector.get(FormControlName).name === name)!.nativeElement;
  const fill = (field: string, value: string) => {
    const control = inputFor(field);
    control.value = value;
    control.dispatchEvent(new Event(control.tagName === 'SELECT' ? 'change' : 'input'));
    fixture.detectChanges();
  };
  const submit = () => {
    panel.querySelector<HTMLButtonElement>('footer button:last-child')!.click();
    fixture.detectChanges();
  };
  const position = (id: string) => panel.querySelector<HTMLInputElement>(`fieldset input[value="${id}"]`);
  const togglePosition = (id: string) => {
    position(id)!.click();
    fixture.detectChanges();
  };

  return { save, inputFor, fill, submit, position, togglePosition };
}

it('saves a driver with multiple additional positions and no contact number', () => {
  const { save, inputFor, fill, submit, position, togglePosition } = mount();

  fill('first_name', 'Marco');
  fill('last_name', 'Reyes');
  fill('hired_on', '2026-03-01');
  fill('position_id', 'office');
  submit();
  expect(save).not.toHaveBeenCalled();
  expect(inputFor('contact').closest('app-field')?.textContent)
    .toContain('This field is required.');

  fill('position_id', 'driver');
  expect(position('driver')).toBeNull();
  togglePosition('office');
  togglePosition('dispatch');
  fill('licence_no', 'N01-23-456789');
  fill('licence_expiry', '2029-01-01');
  submit();

  expect(save).toHaveBeenCalledTimes(1);
  const [payload] = save.mock.calls[0];
  expect(payload.get('first_name')).toBe('Marco');
  expect(payload.get('position_id')).toBe('driver');
  expect(JSON.parse(String(payload.get('additional_position_ids')))).toEqual(['office', 'dispatch']);
  expect(payload.has('contact')).toBe(false);
});

it('loads existing additional positions and clears them when they are unchecked or promoted to primary', () => {
  const { save, fill, submit, position, togglePosition } = mount({
    id: 'employee',
    first_name: 'Marco',
    last_name: 'Reyes',
    hired_on: '2026-03-01',
    contact: '09123456789',
    position_id: 'office',
    additional_positions: [{ id: 'dispatch', name: 'Dispatcher' }, { id: 'driver', name: 'Driver' }],
  } as Employee);

  expect(position('driver')?.checked).toBe(true);
  expect(position('dispatch')?.checked).toBe(true);
  togglePosition('driver');
  fill('position_id', 'dispatch');
  expect(position('dispatch')).toBeNull();

  submit();
  expect(save).toHaveBeenCalledTimes(1);
  const [payload, id] = save.mock.calls[0];
  expect(id).toBe('employee');
  expect(payload.get('position_id')).toBe('dispatch');
  expect(payload.get('additional_position_ids')).toBe('[]');
});

it('accepts a starting salary when creating an employee', () => {
  const { save, fill, submit } = mount();
  fill('first_name', 'Elena');
  fill('last_name', 'Reyes');
  fill('hired_on', '2026-12-01');
  fill('position_id', 'office');
  fill('contact', '09123456789');
  fill('amount', '18000');
  submit();

  expect(save).toHaveBeenCalledTimes(1);
  const [payload] = save.mock.calls[0];
  expect(payload.get('amount_cents')).toBe('1800000');
  expect(payload.has('effective_from')).toBe(false);
});

it('sends office and helper pay separately for an employee with both positions', () => {
  const { save, fill, submit, togglePosition } = mount();
  fill('first_name', 'Alex');
  fill('last_name', 'Reyes');
  fill('hired_on', '2026-12-01');
  fill('position_id', 'office');
  fill('contact', '09123456789');
  togglePosition('helper');
  fill('office_amount', '18000');
  fill('crew_amount', '500');
  fill('crew_basis', 'per_trip');
  submit();

  expect(save).toHaveBeenCalledTimes(1);
  const [payload] = save.mock.calls[0];
  expect(JSON.parse(String(payload.get('office_pay')))).toEqual({ amount_cents: 1_800_000 });
  expect(JSON.parse(String(payload.get('crew_pay')))).toEqual({ amount_cents: 50_000, pay_basis: 'per_trip' });
  expect(payload.has('amount_cents')).toBe(false);
});

it('saves the effective date of negotiated pay on an employee profile', () => {
  const { save, fill, submit } = mount({
    id: 'employee',
    first_name: 'Elena',
    last_name: 'Reyes',
    hired_on: '2026-12-01',
    contact: '09123456789',
    position_id: 'office',
  } as Employee);

  fill('amount', '18000.50');
  fill('effective_from', '2026-12-01');
  submit();

  expect(save).toHaveBeenCalledTimes(1);
  const [payload, id] = save.mock.calls[0];
  expect(id).toBe('employee');
  expect(payload.get('amount_cents')).toBe('1800050');
  expect(payload.get('effective_from')).toBe('2026-12-01');
});
