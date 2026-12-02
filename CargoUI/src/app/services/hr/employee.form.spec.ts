import { TestBed } from '@angular/core/testing';
import { FormControlName } from '@angular/forms';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { RecordDialog } from '../../shared/record-dialog';
import { RecordForm } from '../../shared/record-form';
import { AccessService } from '../identity/access.service';
import { employeeSpec } from './employee.form';
import { EmployeeService } from './employee.service';

it('saves a driver without a contact number after switching from an office position', () => {
  const save = vi.fn((_payload: FormData) => of({ id: 'new-driver' }));
  TestBed.configureTestingModule({
    providers: [
      { provide: EmployeeService, useValue: { save } },
      {
        provide: AccessService,
        useValue: {
          positions: () => of({ data: [
            { id: 'office', key: 'office-staff', name: 'Office staff', drives: false },
            { id: 'driver', key: 'driver', name: 'Driver', drives: true },
          ] }),
        },
      },
    ],
  });
  const fixture = TestBed.createComponent(RecordForm);
  TestBed.inject(RecordDialog).create(TestBed.runInInjectionContext(employeeSpec));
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

  fill('first_name', 'Marco');
  fill('last_name', 'Reyes');
  fill('hired_on', '2026-03-01');
  fill('position_id', 'office');
  submit();
  expect(save).not.toHaveBeenCalled();
  expect(inputFor('contact').closest('app-field')?.textContent)
    .toContain('This field is required.');

  fill('position_id', 'driver');
  const additional = panel.querySelector<HTMLSelectElement>(
    'select[formcontrolname="additional_position_ids"]',
  )!;
  Array.from(additional.options).find((option) => option.textContent?.trim() === 'Office staff')!.selected = true;
  additional.dispatchEvent(new Event('change'));
  fixture.detectChanges();
  fill('licence_no', 'N01-23-456789');
  fill('licence_expiry', '2029-01-01');
  submit();

  expect(save).toHaveBeenCalledTimes(1);
  const [payload] = save.mock.calls[0];
  expect(payload.get('first_name')).toBe('Marco');
  expect(payload.get('position_id')).toBe('driver');
  expect(JSON.parse(String(payload.get('additional_position_ids')))).toEqual(['office']);
  expect(payload.has('contact')).toBe(false);
});
