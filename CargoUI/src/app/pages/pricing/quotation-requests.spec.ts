import { TestBed } from '@angular/core/testing';
import { EMPTY, of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ApiService } from '../../services/shared/api.service';
import { QuotationRequests } from './quotation-requests';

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
