import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { afterEach, expect, it, vi } from 'vitest';

import { environment } from '../../../environments/environment';
import { DocumentsPage } from './documents.page';

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it('downloads a document from the list and from its fit-width preview', () => {
  const blobUrl = 'blob:https://shareholders.example/document';
  const createObjectURL = vi.fn(() => blobUrl);
  const revokeObjectURL = vi.fn();
  vi.stubGlobal('URL', class extends URL {
    static override createObjectURL = createObjectURL;
    static override revokeObjectURL = revokeObjectURL;
  });

  TestBed.configureTestingModule({
    providers: [provideHttpClient(), provideHttpClientTesting()],
  });
  const http = TestBed.inject(HttpTestingController);
  const fixture = TestBed.createComponent(DocumentsPage);
  const page = fixture.nativeElement as HTMLElement;
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/documents`;
  http.expectOne(endpoint + '?page=1').flush({
    data: {
      categories: { financial: 'Financial reports' },
      companies: { cargo_rush: 'Cargo Rush' },
      document_company: 'cargo_rush',
      can_upload: false,
      documents: [{
        id: 'report',
        title: 'Billing report',
        document_company: 'cargo_rush',
        category: 'financial',
        mime_type: 'application/pdf',
        created_at: '2026-12-17T00:00:00Z',
      }],
      page: 1,
      last_page: 1,
      total: 1,
    },
  });
  fixture.detectChanges();

  const savedFiles: { url: string; filename: string }[] = [];
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
    savedFiles.push({ url: this.href, filename: this.download });
  });
  const download = page.querySelector<HTMLButtonElement>('button[aria-label="Download Billing report"]')!;
  download.click();
  fixture.detectChanges();
  expect(download.disabled).toBe(true);
  http.expectOne(endpoint + '/report').flush(new Blob(), { status: 404, statusText: 'Not Found' });
  fixture.detectChanges();
  expect(page.querySelector('[role="alert"]')?.textContent).toContain('Could not download');
  expect(download.disabled).toBe(false);
  download.click();
  const downloadRequest = http.expectOne(endpoint + '/report');
  expect(downloadRequest.request.withCredentials).toBe(true);
  downloadRequest.flush(new Blob(['%PDF'], { type: 'application/pdf' }));
  fixture.detectChanges();
  expect(savedFiles).toEqual([{ url: blobUrl, filename: 'Billing report.pdf' }]);
  expect(page.querySelector('[role="alert"]')).toBeNull();

  const dialog = page.querySelector('dialog')!;
  Object.defineProperty(dialog, 'showModal', {
    value: () => { dialog.open = true; },
  });
  page.querySelector<HTMLButtonElement>('button[aria-label="View Billing report"]')!.click();
  fixture.detectChanges();
  expect(dialog.querySelector('[role="status"]')?.textContent).toContain('Opening document');

  http.expectOne(endpoint + '/report').flush(new Blob(['%PDF'], { type: 'application/pdf' }));
  fixture.detectChanges();
  expect(dialog.querySelector('h2')?.textContent).toContain('Billing report');
  expect(dialog.querySelector('iframe')?.getAttribute('src')).toBe(blobUrl + '#view=FitH&navpanes=0');
  expect(dialog.querySelector('a[target="_blank"]')?.getAttribute('href')).toBe(blobUrl);
  expect(dialog.querySelector('a[download]')?.getAttribute('href')).toBe(blobUrl);
  expect(dialog.querySelector('a[download]')?.getAttribute('download')).toBe('Billing report.pdf');

  dialog.open = false;
  dialog.dispatchEvent(new Event('close'));
  fixture.detectChanges();
  expect(revokeObjectURL).toHaveBeenCalledWith(blobUrl);
  expect(dialog.querySelector('iframe')).toBeNull();
  http.verify();
});

it('switches company tabs and lets uploaders choose either company or both', async () => {
  TestBed.configureTestingModule({
    providers: [provideHttpClient(), provideHttpClientTesting()],
  });
  const http = TestBed.inject(HttpTestingController);
  const fixture = TestBed.createComponent(DocumentsPage);
  const page = fixture.nativeElement as HTMLElement;
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/documents`;
  const catalog = {
    categories: { permits: 'Permits & licenses' },
    companies: { cargo_rush: 'Cargo Rush', eisenlink: 'Eisenlink' },
    can_upload: true,
    documents: [],
    page: 1,
    last_page: 1,
    total: 0,
  };
  http.expectOne(endpoint + '?page=1').flush({ data: { ...catalog, document_company: 'cargo_rush' } });
  fixture.detectChanges();
  page.querySelector<HTMLButtonElement>('#document-tab-eisenlink')!.click();
  const request = http.expectOne(({ url, params }) => url === endpoint && params.get('document_company') === 'eisenlink');
  request.flush({ data: { ...catalog, document_company: 'eisenlink' } });
  fixture.detectChanges();
  expect(page.querySelector('#document-tab-eisenlink')?.getAttribute('aria-selected')).toBe('true');
  expect(page.querySelector('#document-panel-cargo_rush')?.hasAttribute('hidden')).toBe(true);

  page.querySelector<HTMLButtonElement>('button[aria-controls="document-upload"]')!.click();
  fixture.detectChanges();
  await fixture.whenStable();
  const company = page.querySelector<HTMLSelectElement>('select[name="document_company"]')!;
  expect(company.value).toBe('eisenlink');
  expect([...company.options].map(option => option.value)).toEqual(['cargo_rush', 'eisenlink', 'both']);
  http.verify();
});

it('checks individual rows or the whole page and downloads the selection as one ZIP', () => {
  const blobUrl = 'blob:https://shareholders.example/archive';
  vi.stubGlobal('URL', class extends URL {
    static override createObjectURL = vi.fn(() => blobUrl);
    static override revokeObjectURL = vi.fn();
  });
  const savedFiles: string[] = [];
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
    savedFiles.push(this.download);
  });
  TestBed.configureTestingModule({
    providers: [provideHttpClient(), provideHttpClientTesting()],
  });
  const http = TestBed.inject(HttpTestingController);
  const fixture = TestBed.createComponent(DocumentsPage);
  const page = fixture.nativeElement as HTMLElement;
  const endpoint = `${environment.apiUrl}/api/v1/shareholders/documents`;
  const report = {
    id: 'report',
    title: 'Billing report',
    document_company: 'cargo_rush',
    category: 'financial',
    mime_type: 'application/pdf',
    created_at: '2026-12-17T00:00:00Z',
  };
  http.expectOne(endpoint + '?page=1').flush({ data: {
    categories: { financial: 'Financial reports' },
    companies: { cargo_rush: 'Cargo Rush' },
    document_company: 'cargo_rush',
    can_upload: false,
    documents: [report, { ...report, id: 'audit', title: 'Audit report' }],
    page: 1,
    last_page: 1,
    total: 2,
  } });
  fixture.detectChanges();

  const bulk = [...page.querySelectorAll('button')].find(button => button.textContent.includes('Download selected'))!;
  const selectAll = page.querySelector<HTMLInputElement>('input[type="checkbox"]:not([aria-label])')!;
  const selectReport = page.querySelector<HTMLInputElement>('input[aria-label="Select Billing report"]')!;
  const selectAudit = page.querySelector<HTMLInputElement>('input[aria-label="Select Audit report"]')!;
  expect(bulk.disabled).toBe(true);
  selectReport.click();
  fixture.detectChanges();
  expect(selectAll.indeterminate).toBe(true);
  expect(selectAudit.checked).toBe(false);
  selectAll.click();
  fixture.detectChanges();
  expect(selectAudit.checked).toBe(true);
  expect(bulk.textContent).toContain('(2)');

  bulk.click();
  const request = http.expectOne(endpoint + '/download');
  expect(request.request.method).toBe('POST');
  expect(request.request.body).toEqual({ ids: ['report', 'audit'] });
  expect(request.request.withCredentials).toBe(true);
  request.flush(new Blob(['ZIP'], { type: 'application/zip' }));
  expect(savedFiles).toEqual(['shareholder-documents.zip']);

  selectAll.click();
  fixture.detectChanges();
  expect(selectReport.checked).toBe(false);
  expect(selectAudit.checked).toBe(false);
  expect(bulk.disabled).toBe(true);
  http.verify();
});
