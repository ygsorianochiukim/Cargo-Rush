import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';

import { environment } from '../../../environments/environment';
import { IdentityService } from '../../services/identity/identity.service';
import { Field } from '../../shared/field';
import { Wordmark } from '../../shared/wordmark';

@Component({
  selector: 'app-login',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ReactiveFormsModule, RouterLink, Field, Wordmark],
  templateUrl: './login.page.html',
})
export class LoginPage {
  private readonly identity = inject(IdentityService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly fb = inject(FormBuilder);

  protected readonly setup = signal(false);
  protected readonly submitting = signal(false);
  protected readonly failure = signal<string | null>(null);

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly form = this.fb.nonNullable.group({
    email: ['', [Validators.required, Validators.email]],
    password: ['', Validators.required],
    new_password: [''],
    new_password_confirmation: [''],
  });

  protected errorFor(name: string): string | null {
    const control = this.form.get(name);
    if (!control || control.valid || !(control.touched || control.dirty)) return null;
    if (control.hasError('required')) return 'This field is required.';
    if (control.hasError('minlength')) return 'Use at least 8 characters.';
    if (control.hasError('email')) return 'Enter a valid email address.';

    return 'Check this value.';
  }

  private messageFor(error: HttpErrorResponse): string {
    if (error.status === 422) {
      return (
        error.error?.errors?.new_password?.[0] ??
        error.error?.errors?.password?.[0] ??
        error.error?.errors?.email?.[0] ??
        error.error?.message ??
        'These credentials do not match our records.'
      );
    }

    if (error.status === 0) {
      return 'Cannot reach the server. Check that CargoApi is running on ' + environment.apiUrl + '.';
    }

    if (error.status === 419) {
      return 'The session token was rejected. Reload the page and try again.';
    }

    if (error.status === 429) {
      return 'Too many sign-in attempts. Wait a minute and try again.';
    }

    if (error.status >= 500) {
      return 'The server hit an error handling that. Check the CargoApi log.';
    }

    return error.error?.message ?? `The server refused that request (${error.status}).`;
  }

  protected cancelSetup(): void {
    this.form.reset({ email: this.form.controls.email.value });
    this.failure.set(null);
    this.setup.set(false);
  }

  protected submit(): void {
    if (this.submitting()) return;
    if (this.form.invalid) {
      this.form.markAllAsTouched();

      return;
    }

    const values = this.form.getRawValue();
    if (this.setup() && values.new_password !== values.new_password_confirmation) {
      this.failure.set('The passwords do not match.');
      return;
    }
    this.submitting.set(true);
    this.failure.set(null);

    this.identity.login(this.setup() ? values : { email: values.email, password: values.password }).subscribe({
      next: () => {
        this.identity.loadNavigation().subscribe();

        const next = this.route.snapshot.queryParamMap.get('next');
        this.router.navigateByUrl(next ?? '/dashboard');
      },
      error: (error: HttpErrorResponse) => {
        this.submitting.set(false);
        if (error.status === 409 && error.error?.code === 'password_change_required') {
          this.setup.set(true);
          return;
        }
        this.failure.set(this.messageFor(error));
      },
    });
  }
}
