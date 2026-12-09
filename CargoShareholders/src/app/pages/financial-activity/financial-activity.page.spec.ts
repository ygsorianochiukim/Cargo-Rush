import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { environment } from '../../../environments/environment';
import { routes } from '../../app.routes';
import { IdentityService } from '../../services/identity/identity.service';
import { FinancialActivity } from './financial-activity.model';
import { FinancialActivityPage } from './financial-activity.page';

describe('Financial Activity records', () => {
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/financial-activity`;
  const url = '/shareholder/financial-activity';
  const report: FinancialActivity = {
    today: '2026-06-08',
    range: { from: '2026-06-01', to: '2026-06-08' },
    updated_at: '2026-06-08T02:00:00+08:00',
    records: [
      {
        key: 'invoice:1',
        reference: 'INV-001',
        category: 'Customer invoice',
        date: '2026-06-01',
        due_date: '2026-06-07',
        amount_cents: 90_000,
        currency: 'PHP',
        status: 'Overdue',
      },
    ],
    page: 1,
    has_more: false,
  };
  const request = (http: HttpTestingController, type: string, page = 1) =>
    http.expectOne(
      (req) =>
        req.url === endpoint &&
        req.params.get('type') === type &&
        req.params.get('page') === String(page),
    );
  const button = (page: HTMLElement, label: string) =>
    Array.from(page.querySelectorAll('button')).find((node) => node.textContent?.trim() === label)!;

  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('opens its own records page and switches from invoices to supplier bill records', async () => {
    HTMLElement.prototype.scrollTo ??= () => {};
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter(routes),
        {
          provide: IdentityService,
          useValue: { me: signal({ company_name: 'Cargo Rush' }), canViewShareholders: () => true },
        },
      ],
    });

    const harness = await RouterTestingHarness.create(url);
    const http = TestBed.inject(HttpTestingController);
    request(http, 'receivables').flush({ data: report });
    harness.detectChanges();
    const page = harness.routeNativeElement!;
    expect(page.querySelector(`a[href="${url}"]`)?.getAttribute('aria-current')).toBe('page');
    expect(page.querySelector('tbody')?.textContent).toContain('INV-001');
    expect(page.querySelector('tbody')?.textContent).toContain('PHP 900.00');
    expect(page.querySelector('app-financial-chart')).toBeNull();

    button(page, 'Payables').click();
    request(http, 'payables').flush({
      data: {
        ...report,
        records: [
          {
            ...report.records[0],
            key: 'bill:1',
            reference: 'BILL-001',
            category: 'Supplier bills',
            amount_cents: 70_000,
          },
        ],
      },
    });
    harness.detectChanges();
    expect(page.querySelector('tbody')?.textContent).toContain('BILL-001');
    expect(page.querySelector('tbody')?.textContent).not.toContain('INV-001');
    expect(page.querySelector('input[name="from"]')).toBeNull();
  });

  it('keeps the date draft when refreshing payment records and paginates within that date range', async () => {
    vi.useFakeTimers();
    const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    const http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(FinancialActivityPage);
    const payment = {
      ...report,
      has_more: true,
      records: [
        {
          key: 'payment:1',
          reference: 'PAY-001',
          category: 'Supplier payment',
          date: '2026-06-05',
          amount_cents: 25_000,
          currency: 'PHP',
          status: 'Paid',
        },
      ],
    };
    try {
      request(http, 'receivables').flush({ data: report });
      fixture.detectChanges();
      const page: HTMLElement = fixture.nativeElement;
      button(page, 'Payments').click();
      request(http, 'payments').flush({ data: payment });
      fixture.detectChanges();
      await fixture.whenStable();

      const from = page.querySelector<HTMLInputElement>('input[name="from"]')!;
      from.value = '2026-06-03';
      from.dispatchEvent(new Event('input', { bubbles: true }));
      vi.advanceTimersByTime(120_000);
      request(http, 'payments').flush({ data: payment });
      fixture.detectChanges();
      expect(from.value).toBe('2026-06-03');

      from.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
      const first = request(http, 'payments');
      expect(first.request.params.get('from')).toBe('2026-06-03');
      const filtered = { ...payment, range: { ...payment.range, from: '2026-06-03' } };
      first.flush({ data: filtered });
      fixture.detectChanges();

      button(page, 'Next').click();
      const next = request(http, 'payments', 2);
      expect(next.request.params.get('from')).toBe('2026-06-03');
      next.flush({ data: { ...filtered, page: 2, has_more: false } });
      fixture.detectChanges();
      expect(page.textContent).toContain('Page 2');

      visibility.mockReturnValue('hidden');
      vi.advanceTimersByTime(120_000);
      http.expectNone((req) => req.url === endpoint);
      fixture.destroy();
      visibility.mockReturnValue('visible');
      vi.advanceTimersByTime(120_000);
      http.expectNone((req) => req.url === endpoint);
    } finally {
      fixture.destroy();
      visibility.mockRestore();
      vi.useRealTimers();
    }
  });
});
