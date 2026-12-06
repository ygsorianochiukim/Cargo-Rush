import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, finalize, firstValueFrom } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { MarketingContact, PostContact, postCaption } from './post-contact';
import { addTruckLogo } from './truck-logo';

interface Brand {
  mission: string;
  vision: string;
  voice: string;
  audience: string;
  guidelines: string | null;
}

const FORMATS = { photo: 'Photo', carousel: 'Carousel', reel: 'Reel', text: 'Text post' };

interface Content {
  format: keyof typeof FORMATS;
  hook: string;
  caption: string;
  cta: string;
  visual_brief: string;
}

interface Draft {
  id: string;
  topic: string;
  content: Content;
  trend: { topic: string; source: string; checked_at: string } | null;
  has_image: boolean;
}

interface MarketingWorkspace {
  contact?: MarketingContact | null;
  brand: Brand | null;
  brand_guide?: Brand | null;
  ai_configured: boolean;
  drafts: Draft[];
}

@Component({
  selector: 'app-marketing-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, Field, FormsModule, PostContact, RouterLink],
  templateUrl: './marketing.page.html',
})
export class MarketingPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly brandOnly = inject(ActivatedRoute).snapshot.data['brandOnly'] === true;
  protected readonly contact = signal<MarketingContact | null>(null);

  protected readonly savedBrand = signal<Brand | null>(null);
  protected readonly brandGuide = signal<Brand | null>(null);
  protected readonly brand = signal<Brand>({ mission: '', vision: '', voice: '', audience: '', guidelines: null });
  protected readonly brandFields = [
    { key: 'mission', label: 'Mission', max: 1000, required: true },
    { key: 'vision', label: 'Vision', max: 1000, required: true },
    { key: 'voice', label: 'Brand voice', max: 500, required: true },
    { key: 'audience', label: 'Target customers', max: 500, required: true },
    { key: 'guidelines', label: 'Products and brand guidelines', max: 1500, required: false },
  ] as const;
  protected readonly formats = FORMATS;
  protected readonly formatKeys = Object.keys(FORMATS) as Content['format'][];
  protected readonly editFields = [
    { key: 'hook', label: 'Hook', max: 250, rows: 2 },
    { key: 'caption', label: 'Caption', max: 2200, rows: 5 },
    { key: 'cta', label: 'Call to action', max: 250, rows: 2 },
    { key: 'visual_brief', label: 'Visual brief or script', max: 1200, rows: 3 },
  ] as const;
  protected readonly topic = signal('');
  protected readonly useTrends = signal(true);
  protected readonly configured = signal(false);
  protected readonly drafts = signal<Draft[]>([]);
  protected readonly selection = signal<Draft | null>(null);
  protected readonly edit = signal<Content | null>(null);
  protected readonly imageEdit = signal<{ file: File; url: string } | 'remove' | null>(null);
  protected readonly savedImage = signal<string | null>(null);
  protected readonly imageLoading = signal(false);
  protected readonly imageLoadError = signal(false);
  protected readonly imageError = signal('');
  protected readonly placingLogo = signal(false);
  protected readonly imagePreview = computed(() => {
    const change = this.imageEdit();
    if (change === 'remove') return null;
    return change?.url ?? this.savedImage();
  });
  protected readonly busy = signal<'load' | 'brand' | 'generate' | 'draft' | null>(null);
  protected readonly loaded = signal(false);
  protected readonly error = signal('');
  protected readonly notice = signal('');
  protected readonly brandReady = computed(() =>
    this.brandFields.every((field) => !field.required || this.brand()[field.key]?.trim()),
  );
  protected readonly brandDirty = computed(() =>
    this.brandFields.some(({ key }) => (this.brand()[key] ?? '') !== (this.savedBrand()?.[key] ?? '')),
  );
  protected readonly draftDirty = computed(() => {
    const current = this.edit();
    const original = this.selection()?.content;
    return current !== null && (this.imageEdit() !== null || current.format !== original?.format ||
      this.editFields.some(({ key }) => current[key] !== original?.[key]));
  });
  protected readonly draftReady = computed(() => this.editFields.every(({ key }) => this.edit()?.[key].trim()));

  constructor() {
    this.destroyRef.onDestroy(() => this.clearImageEdit());
    effect((onCleanup) => {
      const draft = this.selection();
      this.savedImage.set(null);
      this.imageLoadError.set(false);
      this.imageLoading.set(draft?.has_image === true);
      if (!draft?.has_image) return;

      let url: string | undefined;
      const request = this.api.blob(`marketing/drafts/${draft.id}/image`).subscribe({
        next: (image) => {
          url = URL.createObjectURL(image);
          this.savedImage.set(url);
          this.imageLoading.set(false);
        },
        error: () => {
          this.imageLoadError.set(true);
          this.imageLoading.set(false);
        },
      });
      onCleanup(() => {
        request.unsubscribe();
        if (url) URL.revokeObjectURL(url);
      });
    });
    this.load();
  }

  protected load(): void {
    this.request('load', this.api.get<MarketingWorkspace>('marketing'), ({ brand, brand_guide, ai_configured, drafts, contact }) => {
      this.brandGuide.set(brand_guide ?? null);
      const profile = brand ?? (this.brandOnly ? brand_guide : null);
      if (profile) this.brand.set(profile);
      this.savedBrand.set(brand);
      this.configured.set(ai_configured);
      this.contact.set(contact ?? null);
      this.drafts.set(drafts);
      if (!this.brandOnly) this.select(drafts[0] ?? null);
      this.loaded.set(true);
    });
  }

  protected async copyCaption(content: Content): Promise<void> {
    try {
      await navigator.clipboard.writeText(postCaption(content, this.contact()));
      this.notice.set('Caption copied.');
    } catch {
      this.error.set('Could not copy the caption. Select and copy the text from the preview.');
    }
  }

  protected changeBrand(key: keyof Brand, value: string): void {
    this.brand.update((brand) => ({ ...brand, [key]: value }));
  }

  protected applyBrandGuide(): void {
    const guide = this.brandGuide();
    if (guide) this.brand.set(guide);
  }

  protected saveBrand(): void {
    if (this.busy() || !this.brandReady() || !this.brandDirty()) return;
    this.request('brand', this.api.put<Brand>('marketing/brand', this.brand()), (brand) => {
      this.brand.set(brand);
      this.savedBrand.set(brand);
      this.notice.set('Brand profile saved.');
    });
  }

  protected generate(): void {
    if (this.busy() || !this.configured() || !this.savedBrand() || this.brandDirty() || this.draftDirty() || !this.topic().trim()) return;
    this.request('generate', this.api.post<Draft[]>('marketing/drafts', {
      topic: this.topic(), use_trends: this.useTrends(),
    }), (drafts) => {
      this.drafts.update((current) => [...drafts, ...current].slice(0, 25));
      this.select(drafts[0] ?? null);
      this.notice.set('Two drafts generated and saved.');
    });
  }

  protected select(draft: Draft | null): void {
    this.clearImageEdit();
    this.imageError.set('');
    if (this.selection() !== draft) this.savedImage.set(null);
    this.selection.set(draft);
    this.edit.set(draft?.content ?? null);
  }

  protected chooseDraft(id: string): void {
    this.select(this.drafts().find((draft) => draft.id === id) ?? null);
  }

  protected changeDraft<K extends keyof Content>(key: K, value: Content[K]): void {
    this.edit.update((content) => content && { ...content, [key]: value });
  }

  protected pickImage(input: HTMLInputElement): void {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) {
      this.imageError.set('Choose a JPG, PNG, or WebP image up to 5 MB.');
      return;
    }

    this.clearImageEdit();
    this.imageError.set('');
    this.imageEdit.set({ file, url: URL.createObjectURL(file) });
  }

  protected removeImage(): void {
    this.clearImageEdit();
    this.imageError.set('');
    if (this.selection()?.has_image) this.imageEdit.set('remove');
  }

  private clearImageEdit(): void {
    const change = this.imageEdit();
    if (change && change !== 'remove') URL.revokeObjectURL(change.url);
    this.imageEdit.set(null);
    this.placingLogo.set(false);
  }

  protected async placeTruckLogo(photo: HTMLImageElement, event: MouseEvent): Promise<void> {
    if (!this.placingLogo() || !photo.naturalWidth || this.busy()) return;
    const source = this.imagePreview();
    const bounds = photo.getBoundingClientRect();
    const x = event.detail === 0 ? .5 : (event.clientX - bounds.left) / bounds.width;
    const y = event.detail === 0 ? .5 : (event.clientY - bounds.top) / bounds.height;
    this.placingLogo.set(false);
    this.imageError.set('');
    try {
      const logo = await firstValueFrom(this.api.blob('marketing/brand/truck-logo'));
      if (this.imagePreview() !== source || this.busy()) return;
      const file = await addTruckLogo(photo, logo, x, y);
      if (this.imagePreview() !== source || this.busy()) return;
      this.clearImageEdit();
      this.imageEdit.set({ file, url: URL.createObjectURL(file) });
    } catch {
      this.imageError.set('Could not place the truck logo. Try reloading the photo.');
    }
  }

  protected saveDraft(): void {
    const selected = this.selection();
    const content = this.edit();
    if (this.busy() || !selected || !content || !this.draftReady() || !this.draftDirty()) return;
    const path = `marketing/drafts/${selected.id}`;
    const image = this.imageEdit();
    let request: Observable<Draft>;
    if (image === null) {
      request = this.api.put<Draft>(path, content);
    } else {
      const form = new FormData();
      form.append('_method', 'PUT');
      for (const [key, value] of Object.entries(content)) form.append(key, value);
      if (image === 'remove') form.append('remove_image', '1');
      else form.append('image', image.file);
      request = this.api.postForm<Draft>(path, form);
    }

    this.request('draft', request, (draft) => {
      this.drafts.update((current) => [draft, ...current.filter(({ id }) => id !== draft.id)]);
      this.select(draft);
      this.notice.set('Draft updated.');
    });
  }

  private request<T>(action: NonNullable<ReturnType<typeof this.busy>>, request: Observable<T>, success: (result: T) => void): void {
    this.busy.set(action);
    this.error.set('');
    this.notice.set('');
    request.pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(null))).subscribe({
      next: success,
      error: (response: HttpErrorResponse) => {
        const errors = response.error?.errors as Record<string, string[]> | undefined;
        this.error.set(Object.values(errors ?? {})[0]?.[0]
          ?? (response.status === 429 ? 'This company has reached its daily generation limit.' : response.error?.message)
          ?? 'Marketing could not complete the request. Please try again.');
      },
    });
  }
}
