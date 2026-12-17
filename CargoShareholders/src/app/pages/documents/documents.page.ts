import { DOCUMENT, DatePipe } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { DomSanitizer } from '@angular/platform-browser';
import { Subscription, finalize } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';

type DocumentCompany = 'cargo_rush' | 'eisenlink';

const FILE_EXTENSIONS: Readonly<Record<string, string>> = {
  'application/pdf': 'pdf',
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/webp': 'webp',
};

interface ShareholderDocument {
  id: string;
  title: string;
  document_company: DocumentCompany | 'both';
  category: string;
  mime_type: string;
  created_at: string;
  resolution_number?: string;
}

interface DocumentList {
  categories: Record<string, string>;
  companies: Partial<Record<DocumentCompany, string>>;
  document_company: DocumentCompany | null;
  can_upload: boolean;
  documents: ShareholderDocument[];
  total: number;
  page: number;
  last_page: number;
}

@Component({
  selector: 'app-shareholder-documents',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, FormsModule, Icon],
  templateUrl: './documents.page.html',
  styleUrls: ['../../shared/report-controls.css', './documents.page.css'],
})
export class DocumentsPage {
  private readonly api = inject(ApiService);
  private readonly dom = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly sanitizer = inject(DomSanitizer);
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('viewer');
  private listRequest?: Subscription;
  private previewRequest?: Subscription;

  protected readonly catalog = signal<DocumentList | null>(null);
  protected readonly company = signal<DocumentCompany | null>(null);
  protected readonly companies = computed(() =>
    Object.entries(this.catalog()?.companies ?? {}) as [DocumentCompany, string][],
  );
  protected readonly category = signal('');
  protected readonly categories = computed(() => Object.entries(this.catalog()?.categories ?? {}));
  protected readonly loading = signal(false);
  protected readonly listFailed = signal(false);
  protected readonly uploading = signal(false);
  protected readonly uploadOpen = signal(false);
  protected readonly uploadCompany = signal<DocumentCompany | null>(null);
  protected readonly uploadError = signal('');
  protected readonly uploaded = signal('');
  protected readonly editing = signal<string | null>(null);
  protected readonly editError = signal('');
  protected readonly savingEdit = signal(false);
  protected readonly downloads = signal<ReadonlyMap<string, 'loading' | 'failed'>>(new Map());
  protected readonly selected = signal<ReadonlySet<string>>(new Set());
  protected readonly allSelected = computed(() => {
    const count = this.catalog()?.documents.length ?? 0;
    return count > 0 && this.selected().size === count;
  });
  protected readonly preparingDownload = signal(false);
  protected readonly selectionDownloadError = signal(false);
  protected readonly viewed = signal<ShareholderDocument | null>(null);
  protected readonly previewUrl = signal<string | null>(null);
  protected readonly previewFailed = signal(false);
  protected readonly supportsInlinePdf = globalThis.navigator?.pdfViewerEnabled !== false;
  protected readonly pdfUrl = computed(() => {
    const url = this.previewUrl();
    return url && this.viewed()?.mime_type === 'application/pdf'
      ? this.sanitizer.bypassSecurityTrustResourceUrl(`${url}#view=FitH&navpanes=0`)
      : null;
  });

  constructor() {
    this.destroyRef.onDestroy(() => this.closePreview());
    this.load();
  }

  protected load(category = this.category(), page = 1, company = this.company()): void {
    this.listRequest?.unsubscribe();
    this.company.set(company);
    this.category.set(category);
    this.editing.set(null);
    this.selected.set(new Set());
    this.selectionDownloadError.set(false);
    this.loading.set(true);
    this.listFailed.set(false);
    this.listRequest = this.api
      .get<DocumentList>('shareholders/documents', { category, page, document_company: company ?? undefined })
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.loading.set(false)),
      )
      .subscribe({
        next: (result) => {
          this.catalog.set(result);
          this.company.set(result.document_company);
        },
        error: (response) => {
          if (response.status === 403 && company !== null) {
            this.load('', 1, null);
          } else {
            this.listFailed.set(true);
          }
        },
      });
  }

  protected selectCompany(company: DocumentCompany): void {
    if (this.company() !== company && !this.uploading()) this.load('', 1, company);
  }

  protected toggleUpload(): void {
    if (!this.uploadOpen()) {
      this.uploadCompany.set(this.company());
      this.uploadError.set('');
    }
    this.uploadOpen.update(open => !open);
  }

  protected navigateCompanies(event: KeyboardEvent): void {
    const companies = this.companies();
    const current = companies.findIndex(([key]) => key === this.company());
    const last = companies.length - 1;
    if (current < 0 || this.uploading()) return;

    const destinations: Record<string, number> = {
      ArrowLeft: (current + last) % companies.length,
      ArrowRight: (current + 1) % companies.length,
      Home: 0,
      End: last,
    };
    const next = destinations[event.key];
    if (next === undefined) return;

    event.preventDefault();
    const tabs = (event.currentTarget as HTMLElement).querySelectorAll<HTMLButtonElement>('[role="tab"]');
    tabs[next]?.focus();
    this.selectCompany(companies[next][0]);
  }

  protected upload(form: HTMLFormElement): void {
    if (this.loading() || this.uploading() || !this.catalog()?.can_upload) return;
    const data = new FormData(form);
    const file = data.get('file');
    this.uploaded.set('');
    if (!(file instanceof File) || file.size === 0 || file.size > 10 * 1024 * 1024) {
      this.uploadError.set('Choose a file up to 10 MB.');
      return;
    }

    this.uploadError.set('');
    this.uploading.set(true);
    this.api
      .postForm<ShareholderDocument>('shareholders/documents', data)
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.uploading.set(false)),
      )
      .subscribe({
        next: (document) => {
          form.reset();
          this.uploadOpen.set(false);
          const destination = document.document_company === 'both'
            ? 'both companies'
            : this.catalog()?.companies[document.document_company];
          const message = destination ? `Document uploaded for ${destination}.` : 'Document uploaded.';
          this.uploaded.set(document.resolution_number ? `${message} Resolution ${document.resolution_number}.` : message);
          this.load(document.category, 1, document.document_company === 'both' ? this.company() : document.document_company);
        },
        error: (response) => {
          const errors = response.error?.errors;
          this.uploadError.set(
            errors?.file?.[0] ??
              errors?.title?.[0] ??
              errors?.category?.[0] ??
              errors?.document_company?.[0] ??
              'The document could not be uploaded. Refresh and try again.',
          );
        },
      });
  }

  protected toggleDocumentEdit(document: ShareholderDocument): void {
    this.editError.set('');
    this.editing.update(id => id === document.id ? null : document.id);
  }

  protected saveDocumentEdit(document: ShareholderDocument, form: HTMLFormElement): void {
    if (this.savingEdit()) return;
    const input = new FormData(form);
    this.editError.set('');
    this.savingEdit.set(true);
    this.api.patch<ShareholderDocument>(`shareholders/documents/${document.id}`, {
      title: String(input.get('title') ?? '').trim(),
      category: input.get('category'),
      original: { title: document.title, category: document.category },
    }).pipe(
      takeUntilDestroyed(this.destroyRef),
      finalize(() => this.savingEdit.set(false)),
    ).subscribe({
      next: updated => {
        this.uploaded.set(updated.resolution_number ? `Document updated under ${updated.resolution_number}.` : 'Document saved.');
        this.load(this.category() ? updated.category : '');
      },
      error: response => this.editError.set(response.error?.errors?.title?.[0] ??
        response.error?.message ?? 'Could not save the document. Try again.'),
    });
  }

  protected view(document: ShareholderDocument): void {
    this.closePreview();
    this.viewed.set(document);
    this.previewFailed.set(false);
    const viewer = this.dialog().nativeElement;
    if (!viewer.open) viewer.showModal();
    this.previewRequest = this.api
      .blob(`shareholders/documents/${document.id}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (content) => this.previewUrl.set(URL.createObjectURL(content)),
        error: () => this.previewFailed.set(true),
      });
  }

  protected download(document: ShareholderDocument): void {
    if (this.downloads().get(document.id) === 'loading') return;
    this.downloads.update(current => new Map(current).set(document.id, 'loading'));
    this.api.blob(`shareholders/documents/${document.id}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (content) => {
          this.saveFile(content, this.downloadName(document));
          this.downloads.update(current => {
            const remaining = new Map(current);
            remaining.delete(document.id);
            return remaining;
          });
        },
        error: () => this.downloads.update(current => new Map(current).set(document.id, 'failed')),
      });
  }

  protected selectDocument(id: string, checked: boolean): void {
    this.selected.update(current => {
      const selection = new Set(current);
      if (checked) selection.add(id);
      else selection.delete(id);
      return selection;
    });
    this.selectionDownloadError.set(false);
  }

  protected selectAllOnPage(checked: boolean): void {
    this.selected.set(new Set(checked ? this.catalog()?.documents.map(document => document.id) : []));
    this.selectionDownloadError.set(false);
  }

  protected downloadSelected(): void {
    if (this.preparingDownload() || this.loading() || this.selected().size === 0) return;
    const documents = this.catalog()?.documents.filter(document => this.selected().has(document.id)) ?? [];
    if (documents.length === 0) return;
    if (documents.length === 1) {
      this.download(documents[0]);
      return;
    }

    this.selectionDownloadError.set(false);
    this.preparingDownload.set(true);
    this.api.postBlobResponse('shareholders/documents/download', { ids: documents.map(document => document.id) })
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.preparingDownload.set(false)))
      .subscribe({
        next: ({ body }) => {
          if (body) this.saveFile(body, 'shareholder-documents.zip');
          else this.selectionDownloadError.set(true);
        },
        error: () => this.selectionDownloadError.set(true),
      });
  }

  private saveFile(content: Blob, filename: string): void {
    const url = URL.createObjectURL(content);
    const link = this.dom.createElement('a');
    link.href = url;
    link.download = filename;
    this.dom.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(URL.revokeObjectURL.bind(URL, url), 1000);
  }

  protected downloadName(document: ShareholderDocument): string {
    const title = document.title.replace(/[<>:"\/\\|?*]/g, '-')
      .replace(/\.(pdf|jpe?g|png|webp)$/i, '').trim().replace(/^\.+|[. ]+$/g, '') || 'document';
    const extension = FILE_EXTENSIONS[document.mime_type];
    return extension ? `${title}.${extension}` : title;
  }

  protected closePreview(): void {
    this.previewRequest?.unsubscribe();
    const url = this.previewUrl();
    if (url) URL.revokeObjectURL(url);
    this.previewUrl.set(null);
    this.viewed.set(null);
  }
}
