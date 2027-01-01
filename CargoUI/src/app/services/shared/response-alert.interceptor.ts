import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { tap } from 'rxjs';
import { environment } from '../../../environments/environment';
import { AUTH_PROBE } from './http-context';
import { ResponseAlerts } from './response-alert.service';

const base = environment.apiUrl + '/api/v1/';
const silent = new Set(['me/office-presence', 'logout']);

export const responseAlertInterceptor: HttpInterceptorFn = (request, next) => {
  if (!['POST', 'PUT', 'PATCH', 'DELETE'].includes(request.method) ||
      !request.url.startsWith(base) || request.context.get(AUTH_PROBE)) {
    return next(request);
  }

  const path = request.url.slice(base.length).split('?')[0];
  if (silent.has(path)) return next(request);

  const alerts = inject(ResponseAlerts);
  alerts.dismiss();
  return next(request).pipe(tap({
    error: (error: HttpErrorResponse) => {
      if (error.status === 401 && path !== 'login') return;
      // A stale-record conflict can close the dialog and reload the list immediately.
      alerts.show(responseMessage(error), error.status === 409);
    },
  }));
};

function responseMessage({ status, error }: HttpErrorResponse): string {
  if (status === 0) return 'Connection lost. Check your connection and confirm whether the changes were saved.';
  if (status === 419) return 'Your session expired. Refresh the page and sign in again.';
  if (status >= 500 || status < 400) return 'Could not confirm the changes. Check the record before trying again.';

  const messages = error?.errors && typeof error.errors === 'object'
    ? Object.values(error.errors).flat()
    : [];
  const message = [...messages, error?.message].find(
    (value): value is string => typeof value === 'string' && !!value.trim(),
  );
  return message?.trim() || 'Could not save the changes. Check your entries and try again.';
}
