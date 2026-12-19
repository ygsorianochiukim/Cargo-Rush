import { TestBed } from '@angular/core/testing';
import { EMPTY, of, Subject } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { QuotationRequests } from './quotation-requests';

it('collapses only the request details, preserves edits and opens details for a new request', async () => {
  const rows = ['First', 'Second'].map((id) => ({
    id, name: id, reference: id, fields: { Cargo: id }, revision: 0, sent_revision: null, estimate_cents: null,
  }));
  TestBed.configureTestingModule({ providers: [{
    provide: ApiService, useValue: { get: () => of({ rows, page: 1, last_page: 1 }) },
  }] });
  const fixture = TestBed.createComponent(QuotationRequests);
  fixture.componentRef.setInput('canManage', true);
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  const requests = page.querySelectorAll<HTMLButtonElement>('button[aria-pressed]');
  requests[0].click();
  await fixture.whenStable();
  const toggle = page.querySelector<HTMLButtonElement>('button[aria-controls="quotation-request-details"]')!;
  const details = page.querySelector<HTMLElement>('#quotation-request-details')!;
  const amount = page.querySelector<HTMLInputElement>('input[type=number]')!;
  amount.value = '1500';
  amount.dispatchEvent(new Event('input'));
  toggle.click();
  await fixture.whenStable();
  expect(toggle.getAttribute('aria-expanded')).toBe('false');
  expect(details.hidden).toBe(true);
  expect(amount.closest('[hidden]')).toBeNull();
  expect(requests[0].getAttribute('aria-pressed')).toBe('true');
  toggle.click();
  await fixture.whenStable();
  expect(details.hidden).toBe(false);
  expect(amount.valueAsNumber).toBe(1500);
  toggle.click();
  await fixture.whenStable();
  requests[1].click();
  await fixture.whenStable();
  expect(details.hidden).toBe(false);
  expect(details.textContent).toContain('Second');
});

it('sends the saved revision once and shows the email copy returned by the server', async () => {
  const result = new Subject<unknown>();
  const post = vi.fn(() => result);
  const row = {
    id: 'request', reference: 'QUOTE-2', email: 'client@example.test', fields: {}, revision: 2,
    estimate_cents: null, sent_revision: null, pricing: {
      lines: [{ label: 'Freight', cents: 100_000 }], vat_cents: 0, total_cents: 100_000,
    },
  };
  TestBed.configureTestingModule({ providers: [{
    provide: ApiService,
    useValue: { get: () => of({ rows: [row], page: 1, last_page: 1 }), post },
  }] });
  const fixture = TestBed.createComponent(QuotationRequests);
  fixture.componentRef.setInput('canManage', true);
  await fixture.whenStable();
  const page = fixture.nativeElement as HTMLElement;
  page.querySelector<HTMLButtonElement>('button[aria-pressed]')!.click();
  await fixture.whenStable();
  const send = Array.from(page.querySelectorAll('button')).find((button) => button.textContent.includes('Email PDF to customer'))!;
  send.click();
  await fixture.whenStable();
  expect(send.disabled).toBe(true);
  expect(send.textContent).toContain('Preparing and sending');
  expect(post).toHaveBeenCalledWith('pricing/quotation-requests/request/send', { revision: 2 });
  result.next({
    ...row, sent_at: '2026-12-18T11:30:00Z', sent_revision: 2, sent_total_cents: 100_000,
    sent_email: { source: 'ai', subject: 'Freight quotation | QUOTE-2', caption: 'Updated quotation', body: 'Please review the attached PDF.' },
  });
  result.complete();
  await fixture.whenStable();
  expect(page.textContent).toContain('AI-assisted');
  expect(page.textContent).toContain('Freight quotation | QUOTE-2');
  expect(page.textContent).toContain('Updated quotation');
  expect(page.textContent).toContain('Please review the attached PDF.');
  expect(page.textContent).not.toContain('Email PDF to customer');
});

it('edits the VAT-inclusive website price and recalculates the included VAT', async () => {
  const put = vi.fn(() => EMPTY);
  TestBed.configureTestingModule({ providers: [{
    provide: ApiService,
    useValue: {
      get: () => of({
        rows: [{
          id: 'request', reference: 'QUOTE-1', name: 'Customer', fields: {}, revision: 0,
          estimate_cents: 112_000, vat_rate_bp: 1200, sent_revision: null,
          initial_pricing: { lines: [{ label: 'Freight', cents: 100_000 }], vat_cents: 12_000, total_cents: 112_000 },
        }],
        page: 1, last_page: 1,
      }),
      put,
    },
  }] });
  const fixture = TestBed.createComponent(QuotationRequests);
  fixture.componentRef.setInput('canManage', true);
  await fixture.whenStable();

  const page = fixture.nativeElement as HTMLElement;
  page.querySelector<HTMLButtonElement>('button[aria-pressed]')!.click();
  await fixture.whenStable();
  const freight = page.querySelector<HTMLInputElement>('input[type=number]')!;
  expect(freight.valueAsNumber).toBe(1120);

  freight.value = '1344';
  freight.dispatchEvent(new Event('input'));
  await fixture.whenStable();
  expect(page.textContent).toMatch(/Included VAT\s*PHP\s*144\.00/);
  expect(page.textContent).toMatch(/Total\s*PHP\s*1,344\.00/);

  freight.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  expect(put).toHaveBeenCalledWith('pricing/quotation-requests/request', {
    revision: 0, vat_inclusive: true, lines: [{ label: 'Freight', cents: 134_400 }],
    terms: null, valid_until: null,
  });
});
