import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { expect, it, vi } from 'vitest';
import { FreightRateSettings } from './freight-rate-settings';

it('browses freight rates by page and finds lanes outside Manila', async () => {
  TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
  const fixture = TestBed.createComponent(FreightRateSettings);
  fixture.componentRef.setInput('mode', 'sea');
  fixture.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  const page = fixture.nativeElement as HTMLElement;
  const services = [{ id: 'sea-lcl-door', label: 'LCL door to door', unit: 'CBM' }];
  const rate = { id: 'example', service: 'sea-lcl-door', origin: 'Bacolod', destination: 'Iloilo City',
    base_cents: null, included_milli: null, excess_cents: null, lead_time: null, listed: true };
  const flush = (currentPage: number, total: number, origin: string, filter: string = '') => {
    const request = http.expectOne(({ url }) => url.endsWith('/pricing/freight-cards/sea'));
    expect(request.request.params.get('page')).toBe(String(currentPage));
    expect(request.request.params.get('origin')).toBe(filter);
    request.flush({ data: { services, rates: [{ ...rate, origin }], pagination: {
      page: currentPage, per_page: 25, total, last_page: Math.ceil(total / 25),
    } } });
  };
  const button = (label: string) => [...page.querySelectorAll('button')].find((option) => option.textContent?.trim() === label)!;
  const expectRoute = (origin: string) => vi.waitFor(() => {
    fixture.detectChanges();
    expect(page.querySelector('tbody')?.textContent ?? '').toContain(origin);
  });

  flush(1, 26, 'Bacolod');
  await expectRoute('Bacolod');
  button('Next').click();
  flush(2, 26, 'Zamboanga City');
  await expectRoute('Zamboanga City');

  const search = page.querySelector<HTMLInputElement>('input[name="filterOrigin"]')!;
  search.value = 'Davao';
  search.dispatchEvent(new Event('input'));
  button('Apply filters').click();
  flush(1, 1, 'Davao City', 'Davao');
  await expectRoute('Davao City');
  expect(page.querySelector('tbody')?.textContent).toContain('Request a quote');

  button('Add rate').click();
  await fixture.whenStable();
  fixture.detectChanges();
  const origin = page.querySelector<HTMLInputElement>('input[name="origin"]')!;
  const destination = page.querySelector<HTMLInputElement>('input[name="destination"]')!;
  origin.value = 'Basco, Batanes';
  origin.dispatchEvent(new Event('input'));
  destination.value = 'Jolo, Sulu';
  destination.dispatchEvent(new Event('input'));
  button('Swap origin and destination').click();
  await fixture.whenStable();
  fixture.detectChanges();
  expect(origin.value).toBe('Jolo, Sulu');
  expect(destination.value).toBe('Basco, Batanes');
  http.verify();
});
