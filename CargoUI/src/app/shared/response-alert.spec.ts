import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { environment } from '../../environments/environment';
import { responseAlertInterceptor } from '../services/shared/response-alert.interceptor';
import { ResponseAlerts } from '../services/shared/response-alert.service';
import { Modal } from './modal';
import { ResponseAlert } from './response-alert';

@Component({
  imports: [Modal, ResponseAlert],
  template: `
    <app-modal title="Confirm disbursement" [(open)]="open">
      <input value="RCPT-8" />
    </app-modal>
    <app-response-alert />
  `,
})
class FormHost {
  readonly open = signal(true);
}

describe('Response alerts', () => {
  const base = environment.apiUrl + '/api/v1/';
  const release = base + 'finance/fund-releases/request-1/release';
  let http: HttpClient;
  let controller: HttpTestingController;
  let alerts: ResponseAlerts;

  // jsdom has the dialog element, but doesn't implement the browser's top layer.
  const stubDialog = !HTMLDialogElement.prototype.showModal;
  beforeAll(() => {
    if (!stubDialog) return;
    HTMLDialogElement.prototype.showModal = function () { this.open = true; };
    HTMLDialogElement.prototype.close = function () { this.open = false; };
  });
  afterAll(() => {
    if (!stubDialog) return;
    Reflect.deleteProperty(HTMLDialogElement.prototype, 'showModal');
    Reflect.deleteProperty(HTMLDialogElement.prototype, 'close');
  });

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(withInterceptors([responseAlertInterceptor])), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpClient);
    controller = TestBed.inject(HttpTestingController);
    alerts = TestBed.inject(ResponseAlerts);
  });

  afterEach(() => {
    vi.useRealTimers();
    controller.verify();
  });

  function fail(method: string, url: string, status: number, body: object) {
    const error = vi.fn();
    http.request(method, url).subscribe({ error });
    controller.expectOne(url).flush(body, { status, statusText: 'Failed' });
    expect(error).toHaveBeenCalledWith(expect.objectContaining({ status }));
  }

  it('shows one popup above the form until acknowledged and preserves the entry on OK or Escape', () => {
    const fixture = TestBed.createComponent(FormHost);
    const el: HTMLElement = fixture.nativeElement;
    fixture.detectChanges();
    const message = 'Insufficient cash on hand. Add funds or reduce the amount.';
    const reject = () => {
      fail('POST', release, 422, { message: 'Invalid input', errors: { amount: [message] } });
      fixture.detectChanges();
      expect(el.querySelector('[role=alert]')).toBeNull();
      expect(el.querySelectorAll('dialog[role=alertdialog][open]')).toHaveLength(1);
      expect(el.querySelector('dialog h3')?.textContent).toContain('Insufficient cash on hand');
      expect(el.querySelector('dialog p')?.textContent).toContain('Add funds or reduce the amount.');
      expect(el.querySelector('input')?.value).toBe('RCPT-8');
    };
    reject();
    el.querySelector<HTMLButtonElement>('dialog button')!.click();
    fixture.detectChanges();
    expect(el.querySelector('dialog')).toBeNull();
    expect(alerts.message()).toBeNull();
    reject();
    el.querySelector('dialog button')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    fixture.detectChanges();
    expect(fixture.componentInstance.open()).toBe(true);
    expect(el.querySelector('input')?.value).toBe('RCPT-8');
    expect(alerts.message()).toBeNull();
    reject();
    http.post(release, {}).subscribe();
    expect(alerts.message()).toBeNull();
    controller.expectOne(release).flush({});
    expect(alerts.message()).toBeNull();
    reject();
    fixture.componentInstance.open.set(false);
    fixture.detectChanges();
    expect(alerts.message()).toBeNull();
  });

  it('keeps stale-record conflicts visible when the dialog closes for a refresh', () => {
    const fixture = TestBed.createComponent(FormHost);
    fixture.detectChanges();
    fail('PATCH', release, 409, { message: 'Already released.' });
    fixture.componentInstance.open.set(false);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('dialog[role=alertdialog][open]').textContent).toContain('Already released.');
  });

  it('requires acknowledgement even after a conflict moves to the page', () => {
    vi.useFakeTimers();
    const close = alerts.registerDialog('release');
    alerts.show('Already released.', true);
    vi.advanceTimersByTime(9000);
    expect(alerts.message()).toBe('Already released.');
    close();
    vi.advanceTimersByTime(9000);
    expect(alerts.message()).toBe('Already released.');
  });

  it('ignores background requests, redirects and unrelated hosts', () => {
    fail('GET', release, 500, {});
    fail('POST', base + 'me/office-presence', 500, {});
    fail('POST', release, 401, {});
    fail('PUT', 'https://example.org/upload', 403, {});
    expect(alerts.message()).toBeNull();
  });

  it('shows one compact payroll warning and leaves subsequent submission errors intact', () => {
    const fixture = TestBed.createComponent(ResponseAlert);
    alerts.warn('₱0 Mart deduction', 'This charge falls after the cutoff.');
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('dialog[open] h3')?.textContent?.trim()).toBe('₱0 Mart deduction');
    expect(el.querySelector('.text-cr-warning')).not.toBeNull();
    fail('POST', release, 422, { message: 'Missing reference.' });
    alerts.dismissWarning();
    fixture.detectChanges();
    expect(el.querySelectorAll('dialog[role=alertdialog][open]')).toHaveLength(1);
    expect(el.querySelector('dialog p')?.textContent).toContain('Missing reference.');
    expect(el.querySelector('.text-cr-warning')).toBeNull();
    expect(el.querySelector('.text-cr-red')).not.toBeNull();
  });

  it('replaces old errors, hides server diagnostics and waits for OK on the page', () => {
    vi.useFakeTimers();
    const fixture = TestBed.createComponent(ResponseAlert);
    fail('PUT', release, 422, { message: 'Missing reference.' });
    expect(alerts.message()).toBe('Missing reference.');
    vi.advanceTimersByTime(6000);
    fail('DELETE', release, 500, { message: 'Internal database details' });
    vi.advanceTimersByTime(2500);
    expect(alerts.message()).toContain('Check the record');
    vi.advanceTimersByTime(9000);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('dialog[open] p')?.textContent).toContain('Check the record');
    el.querySelector<HTMLButtonElement>('dialog button')!.click();
    fixture.detectChanges();
    expect(el.querySelector('dialog')).toBeNull();
    expect(alerts.message()).toBeNull();
  });
});
