import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it } from 'vitest';

import { EmployeeService } from '../../services/hr/employee.service';
import { AccessService } from '../../services/identity/access.service';
import { IdentityService } from '../../services/identity/identity.service';
import { RecordDialog } from '../../shared/record-dialog';
import { EmployeesPage } from './employees.page';

it('pages employees and company logins independently and searches across both tables', () => {
  const employees = Array.from({ length: 12 }, (_, index) => ({
    id: String(index + 1),
    first_name: 'Employee',
    last_name: String(index + 1),
    full_name: `Employee ${index + 1}`,
    employee_no: `EMP-${index + 1}`,
    email: index === 11 ? 'match@example.test' : null,
    status: 'active',
  }));
  const logins = Array.from({ length: 12 }, (_, index) => ({
    id: index + 100,
    name: `Account ${index + 1}`,
    email: index === 11 ? 'admin-match@example.test' : null,
    role_label: 'Administrator',
  }));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { can: () => true, me: () => ({
      id: 111, name: 'Test Business Owner', email: 'admin-match@example.test', role: 'administrator',
    }) } },
    { provide: AccessService, useValue: { positions: () => of({ data: [] }), roles: () => of({ data: [] }) } },
    { provide: EmployeeService, useValue: {
      list: () => of({ data: employees }),
      unlinkedLogins: () => of({ data: logins }),
      overview: () => of({ headcount: 12, active: 12, inactive: 0, without_account: 12, by_position: [] }),
    } },
  ] });
  const fixture = TestBed.createComponent(EmployeesPage);
  fixture.detectChanges();
  const page = fixture.nativeElement as HTMLElement;
  const tables = page.querySelectorAll('table');
  expect(tables[0].tBodies[0].rows).toHaveLength(10);
  expect(tables[1].tBodies[0].rows).toHaveLength(10);

  page.querySelector<HTMLButtonElement>('[aria-label="Next page"]')!.click();
  fixture.detectChanges();
  expect(tables[0].tBodies[0].rows).toHaveLength(2);
  expect(tables[1].tBodies[0].rows).toHaveLength(10);

  const search = page.querySelector<HTMLInputElement>('input[type="search"]')!;
  search.value = 'MATCH@example.test';
  search.dispatchEvent(new Event('input'));
  fixture.detectChanges();
  expect(tables[0].tBodies[0].rows).toHaveLength(1);
  expect(tables[0].tBodies[0].textContent).toContain('Employee 12');
  expect(tables[1].tBodies[0].rows).toHaveLength(1);
  expect(tables[1].tBodies[0].textContent).toContain('Account 12');
  expect(tables[1].tBodies[0].textContent).toContain('(you)');

  const setup = [...tables[1].querySelectorAll('button')]
    .find((button) => button.textContent?.trim() === 'Set up my employee record');
  expect(setup).toBeDefined();
  setup!.click();

  const dialog = TestBed.inject(RecordDialog);
  expect(dialog.open()).toBe(true);
  expect(dialog.record()).toBeNull();
  expect(dialog.defaults()).toEqual({
    first_name: 'Test Business', last_name: 'Owner', email: 'admin-match@example.test',
  });

  dialog.announceSaved({
    ...employees[11], full_name: 'Test Business Owner', email: 'admin-match@example.test',
  });
  fixture.detectChanges();
  expect([...page.querySelectorAll('button')].some(
    (button) => button.textContent?.trim() === 'Link my administrator login',
  )).toBe(true);
});
