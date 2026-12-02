import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { expect, it, vi } from 'vitest';

import { ReportIssue } from './report-issue';
import { TicketService } from './ticket.service';

it('submits the page, issue text, and uploaded screenshot, then opens a fresh form', async () => {
  const report = vi.fn((_body: FormData) => of({ id: 'new-ticket' }));
  TestBed.configureTestingModule({
    providers: [provideRouter([]), { provide: TicketService, useValue: { report } }],
  });
  const fixture = TestBed.createComponent(ReportIssue);
  fixture.componentRef.setInput('page', '/trips');
  fixture.componentRef.setInput('open', true);
  fixture.detectChanges();
  await fixture.whenStable();

  const panel: HTMLElement = fixture.nativeElement;
  const enter = (name: string, value: string) => {
    const control = panel.querySelector<HTMLInputElement>(`[name="${name}"]`)!;
    control.value = value;
    control.dispatchEvent(new Event('input', { bubbles: true }));
    fixture.detectChanges();
  };
  enter('title', 'Cutoff list is empty');
  enter('description', 'Open Trips and select the cutoff.');

  const photo = new File(['sample'], 'page.png', { type: 'image/png' });
  const upload = panel.querySelector<HTMLInputElement>('input[type="file"]')!;
  Object.defineProperty(upload, 'files', { value: [photo] });
  upload.dispatchEvent(new Event('change', { bubbles: true }));
  fixture.detectChanges();
  expect(panel.querySelector('img')).toBeTruthy();

  panel.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await fixture.whenStable();
  fixture.detectChanges();

  expect(report).toHaveBeenCalledTimes(1);
  const [payload] = report.mock.calls[0];
  expect(payload.get('title')).toBe('Cutoff list is empty');
  expect(payload.get('page')).toBe('/trips');
  expect((payload.get('screenshot') as File).type).toBe('image/png');
  expect(panel.querySelector('footer')?.textContent).toContain('My Tickets');

  panel.querySelector<HTMLButtonElement>('[aria-label="Close dialog"]')!.click();
  fixture.detectChanges();
  fixture.componentInstance.open.set(true);
  fixture.detectChanges();
  await fixture.whenStable();
  expect(panel.querySelector<HTMLInputElement>('[name="title"]')?.value).toBe('');
});
