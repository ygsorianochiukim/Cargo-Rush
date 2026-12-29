import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { throwError } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { IdentityService } from '../../services/identity/identity.service';
import { LoginPage } from './login.page';

it('requires confirmation after a temporary login and keeps setup fields out of normal login', () => {
  const login = vi.fn(() => throwError(() => new HttpErrorResponse({
    status: 409, error: { code: 'password_change_required' },
  })));
  TestBed.configureTestingModule({ providers: [
    provideRouter([]),
    { provide: IdentityService, useValue: { login } },
  ] });
  const fixture = TestBed.createComponent(LoginPage);
  const page = fixture.nativeElement as HTMLElement;
  const enter = (field: string, value: string) => {
    const input = page.querySelector<HTMLInputElement>('[formControlName="' + field + '"]')!;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  };
  const submit = () => {
    page.querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
    fixture.detectChanges();
  };
  fixture.detectChanges();
  const email = 'worker@example.test';
  const password = 'temporary password';
  enter('email', email);
  enter('password', password);
  submit();
  expect(login).toHaveBeenCalledWith({ email, password });
  expect(page.textContent).toContain('Create your password');
  enter('new_password', 'abcdefg');
  enter('new_password_confirmation', 'abcdefg');
  submit();
  expect(login).toHaveBeenCalledTimes(1);
  expect(page.textContent).toContain('Use at least 8 characters.');
  const next = 'abcdefgh';
  enter('new_password', next);
  enter('new_password_confirmation', 'mismatch');
  submit();
  expect(login).toHaveBeenCalledTimes(1);
  expect(page.textContent).toContain('do not match');
  enter('new_password_confirmation', next);
  submit();
  expect(login).toHaveBeenLastCalledWith({ email, password, new_password: next, new_password_confirmation: next });
  page.querySelector<HTMLButtonElement>('button[type="button"]')!.click();
  fixture.detectChanges();
  expect(page.querySelector<HTMLInputElement>('[formControlName="password"]')!.value).toBe('');
});
