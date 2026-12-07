import { DatePipe, NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Observable, catchError, concatMap, finalize, firstValueFrom, from, map, of, toArray } from 'rxjs';

import { ApiService } from '../../services/shared/api.service';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { HiringPreview } from './hiring-preview';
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
const HIRING_DEFAULTS = {
  position_ids: [] as string[], job_title: '', location: '', schedule: '', apply: '', urgent: false, visual: 'worker',
  pay_basis: '', pay_amount: null as number | null, allowance_offered: false,
  allowance_amount: null as number | null, allowance_basis: '', benefits: '',
};

type HiringListing = Partial<Omit<typeof HIRING_DEFAULTS, 'position_ids' | 'pay_basis' | 'allowance_basis'>> & {
  pay_basis?: string | null;
  allowance_basis?: string | null;
};

interface Content {
  format: keyof typeof FORMATS;
  hook: string;
  caption: string;
  cta: string;
  visual_brief: string;
  hiring?: {
    position_id?: string | null;
    positions?: { id: string; name: string }[];
  };
}

interface Draft {
  id: string;
  topic: string;
  content: Content;
  trend: { topic: string; source: string; checked_at: string } | null;
  has_image: boolean;
  review_status?: 'publishing' | 'published' | 'publish_failed' | null;
  facebook_post_id?: string | null;
  archived_at?: string | null;
}

interface MarketingWorkspace {
  company_name?: string | null;
  contact?: MarketingContact | null;
  brand: Brand | null;
  brand_guide?: Brand | null;
  ai_configured: boolean;
  hiring_graphics_available: boolean;
  hiring_facebook_page?: string | null;
  hiring_positions: { id: string; name: string; job_description: string | null; qualifications: string[] }[];
  hiring_visuals: Record<string, { label: string; alt: string }>;
  drafts: Draft[];
}

@Component({
  selector: 'app-marketing-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, DatePipe, Field, FormsModule, HiringPreview, NgTemplateOutlet, PostContact, RouterLink],
  templateUrl: './marketing.page.html',
})
export class MarketingPage {
  private readonly api = inject(ApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly routeData = inject(ActivatedRoute).snapshot.data;
  protected readonly brandOnly = this.routeData['brandOnly'] === true;
  protected readonly hiringOnly = this.routeData['hiringOnly'] === true;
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
  protected readonly hiringAvailable = signal(false);
  protected readonly hiringPositions = signal<MarketingWorkspace['hiring_positions']>([]);
  protected readonly hiringCompany = signal('');
  private readonly hiringAssets = signal<Record<string, string>>({});
  protected readonly hiringVisuals = signal<{ id: string; label: string; alt: string }[]>([]);
  protected readonly hiringLogo = computed(() => this.hiringAssets()['logo'] ?? null);
  protected readonly hiringPhoto = computed(() => this.hiringAssets()[this.hiring().visual] ?? null);
  protected readonly hiringPhotoAlt = computed(() =>
    this.hiringVisuals().find(({ id }) => id === this.hiring().visual)?.alt ?? '',
  );
  protected readonly payBases = [
    { value: 'per_trip', label: 'Per trip' },
    { value: 'daily', label: 'Daily' },
    { value: 'monthly', label: 'Monthly' },
  ];
  protected readonly hiring = signal({ ...HIRING_DEFAULTS });
  protected readonly hiringView = signal<'create' | 'drafts' | 'post' | 'archive'>('create');
  protected readonly archivedHiring = signal<{ drafts: Draft[]; page: number; lastPage: number } | null>(null);
  protected readonly hiringFacebookPage = signal<string | null>(null);
  protected readonly postPositionId = signal('');
  protected readonly confirmHiringPost = signal(false);
  protected readonly checkedHiringIds = signal(new Set<string>());
  protected readonly hiringPostErrors = signal<Record<string, string>>({});
  protected readonly hiringPostType = signal<'single' | 'multiple'>('single');
  protected readonly selectedHiringPositions = computed(() =>
    this.hiring().position_ids.flatMap((id) => {
      const position = this.hiringPositions().find((row) => row.id === id);
      return position ? [position] : [];
    }),
  );
  protected readonly availableHiringPositions = computed(() =>
    this.hiringPositions().filter(({ id }) => !this.hiring().position_ids.includes(id)),
  );
  protected readonly hiringPosition = computed(() =>
    this.selectedHiringPositions().length === 1 ? this.selectedHiringPositions()[0] : undefined,
  );
  protected readonly hiringPositionName = computed(() => {
    const names = this.selectedHiringPositions().map(({ name }) => name).join(' • ');
    return Array.from(names).length > 48 && this.selectedHiringPositions().length > 1 ? 'Multiple openings' : names;
  });
  protected readonly qualifications = computed(() => this.hiringPosition()?.qualifications ?? []);
  protected readonly hiringPreviewDetails = computed(() => ({
    ...this.hiring(),
    responsibilities: this.hiringPosition()?.job_description ?? '',
  }));
  protected readonly hiringPosterTitle = computed(() =>
    this.hiring().job_title.trim().replace(/\s+/g, ' ') || this.hiringPositionName(),
  );
  protected readonly hiringReady = computed(() => {
    const { location, apply } = this.hiring();
    const minimumRoles = this.hiringPostType() === 'multiple' ? 2 : 1;
    return this.selectedHiringPositions().length >= minimumRoles && !!location.trim() && !!apply.trim();
  });
  protected readonly useTrends = signal(true);
  protected readonly configured = signal(false);
  protected readonly drafts = signal<Draft[]>([]);
  protected readonly postPositions = computed(() => {
    const active = this.hiringPositions().filter((position) =>
      this.drafts().some((draft) => this.draftMatchesPosition(draft, position)),
    );
    const positions = new Map(active.map(({ id, name }) => [id, { id, name }]));
    for (const draft of this.drafts()) {
      const hiring = draft.content.hiring;
      const snapshots = hiring?.positions ?? (hiring?.position_id ? [{ id: hiring.position_id, name: draft.topic }] : []);
      for (const position of snapshots) {
        if (!positions.has(position.id)) positions.set(position.id, position);
      }
    }
    return [...positions.values()].sort((a, b) => a.name.localeCompare(b.name));
  });
  protected readonly postDrafts = computed(() => {
    const position = this.postPositions().find(({ id }) => id === this.postPositionId());
    return position ? this.drafts().filter((draft) => this.draftMatchesPosition(draft, position)) : this.drafts();
  });
  protected readonly checkedHiringDrafts = computed(() =>
    this.drafts().filter((draft) => this.checkedHiringIds().has(draft.id) && draft.has_image && !draft.review_status),
  );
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
  protected readonly busy = signal<'load' | 'brand' | 'generate' | 'draft' | 'reuse' | 'publish' | 'archive' | null>(null);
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
      if (!this.hiringOnly || !this.loaded()) return;
      const visuals = this.hiringVisuals();
      const assets = [
        ...visuals.map(({ id }) => ({ id, path: 'marketing/hiring/photo', query: { visual: id } })),
        ...(this.brandGuide() ? [{ id: 'logo', path: 'marketing/brand/truck-logo', query: undefined }] : []),
      ];
      const urls: string[] = [];
      this.hiringAssets.set({});
      const requests = assets.map(({ id, path, query }) =>
        this.api.blob(path, query).subscribe({
          next: (blob) => {
            const url = URL.createObjectURL(blob);
            urls.push(url);
            this.hiringAssets.update((saved) => ({ ...saved, [id]: url }));
          },
          error: () => undefined,
        }),
      );
      onCleanup(() => {
        requests.forEach((request) => request.unsubscribe());
        urls.forEach((url) => URL.revokeObjectURL(url));
      });
    });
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
    const query = this.brandOnly ? undefined : { kind: this.hiringOnly ? 'hiring' : 'marketing' };
    this.request('load', this.api.get<MarketingWorkspace>('marketing', query), ({
      brand, brand_guide, ai_configured, drafts, contact, hiring_graphics_available, hiring_facebook_page,
      hiring_positions, hiring_visuals, company_name,
    }) => {
      this.brandGuide.set(brand_guide ?? null);
      const profile = brand ?? (this.brandOnly ? brand_guide : null);
      if (profile) this.brand.set(profile);
      this.savedBrand.set(brand);
      this.configured.set(ai_configured);
      this.hiringAvailable.set(hiring_graphics_available);
      this.hiringFacebookPage.set(hiring_facebook_page ?? null);
      this.hiringPositions.set(hiring_positions);
      this.hiringVisuals.set(Object.entries(hiring_visuals ?? {}).map(([id, visual]) => ({ id, ...visual })));
      this.hiringCompany.set(brand_guide ? 'Cargorush Trucking Services' : (company_name ?? ''));
      if (this.hiringOnly && brand_guide && !this.hiring().location) {
        this.changeHiring('location', 'Iponan, Cagayan de Oro City');
      }
      this.contact.set(contact ?? null);
      this.drafts.set(drafts);
      if (!this.brandOnly) this.select(drafts[0] ?? null);
      this.loaded.set(true);
    });
  }

  protected async copyCaption(content: Content): Promise<void> {
    try {
      await navigator.clipboard.writeText(postCaption(content, content.hiring ? null : this.contact()));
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

  protected changeHiring<K extends keyof ReturnType<typeof this.hiring>>(key: K, value: ReturnType<typeof this.hiring>[K]): void {
    this.hiring.update((details) => ({ ...details, [key]: value }));
  }

  protected changeHiringPosition(positionId: string): void {
    this.hiring.update((details) => ({
      ...details, position_ids: positionId ? [positionId] : [], job_title: '',
    }));
  }

  protected setHiringPostType(type: 'single' | 'multiple'): void {
    if (type === this.hiringPostType()) return;
    this.hiringPostType.set(type);
    if (type === 'single') this.changeHiringPosition(this.hiring().position_ids[0] ?? '');
    else this.changeHiring('job_title', '');
  }

  protected addHiringPosition(positionId: string): void {
    const ids = this.hiring().position_ids;
    if (!positionId || ids.length >= 3 || ids.includes(positionId)) return;
    this.changeHiring('position_ids', [...ids, positionId]);
  }

  protected removeHiringPosition(positionId: string): void {
    this.changeHiring('position_ids', this.hiring().position_ids.filter((id) => id !== positionId));
  }

  protected hiringThumbnail(id: string): string | null {
    return this.hiringAssets()[id] ?? null;
  }

  protected reuseHiringListing(): void {
    const positionId = this.hiringPosition()?.id;
    if (!positionId || this.busy()) return;

    this.request('reuse', this.api.get<{ listing: HiringListing | null }>(
      `marketing/hiring/positions/${positionId}/last-listing`,
    ), ({ listing }) => {
      if (!listing) {
        this.notice.set('No previous hiring listing for this position.');
        return;
      }
      this.hiring.set({
        ...HIRING_DEFAULTS,
        ...listing,
        position_ids: [positionId],
        pay_basis: listing.pay_basis ?? '',
        allowance_basis: listing.allowance_basis ?? '',
      });
      this.notice.set('Previous listing loaded. Review the details before creating the new draft.');
    });
  }

  protected generateHiring(): void {
    if (this.busy() || !this.hiringAvailable() || !this.hiringReady() || this.draftDirty()) return;
    const details = this.hiring();
    this.request('generate', this.api.post<Draft>('marketing/drafts/hiring', {
      ...details,
      pay_amount: details.pay_basis ? details.pay_amount : null,
      allowance_amount: details.allowance_offered ? details.allowance_amount : null,
      allowance_basis: details.allowance_offered ? details.allowance_basis : null,
    }), (draft) => {
      this.drafts.update((current) => [draft, ...current].slice(0, 25));
      this.select(draft);
      this.hiringView.set('drafts');
      this.notice.set('Hiring draft saved.');
    });
  }

  protected select(draft: Draft | null): void {
    this.confirmHiringPost.set(false);
    this.clearImageEdit();
    this.imageError.set('');
    if (this.selection() !== draft) this.savedImage.set(null);
    this.selection.set(draft);
    this.edit.set(draft?.content ?? null);
  }

  protected chooseDraft(id: string): void {
    this.select(this.drafts().find((draft) => draft.id === id) ?? null);
  }

  protected openHiringPost(): void {
    if (this.busy() || this.draftDirty()) return;
    this.confirmHiringPost.set(false);
    this.hiringView.set('post');
  }

  protected openHiringArchive(page = 1): void {
    if (this.busy() || this.draftDirty()) return;
    this.hiringView.set('archive');
    this.confirmHiringPost.set(false);
    this.archivedHiring.set(null);
    this.request('archive', this.api.envelope<Draft[]>('marketing/hiring/archive', { page }), ({ data, meta }) => {
      this.archivedHiring.set({
        drafts: data,
        page: Number(meta?.['page'] ?? page),
        lastPage: Number(meta?.['last_page'] ?? 1),
      });
    });
  }

  protected setHiringArchived(draft: Draft, archived: boolean): void {
    if (this.busy() || this.draftDirty() || draft.review_status === 'publishing') return;
    this.request('archive', this.api.put<Draft>(`marketing/drafts/${draft.id}/hiring-archive`, { archived }), (updated) => {
      if (archived) {
        this.drafts.update((rows) => rows.filter(({ id }) => id !== updated.id));
        this.toggleHiringDraft(updated.id, false);
        if (this.selection()?.id === updated.id) this.select(null);
        if (!this.postPositions().some(({ id }) => id === this.postPositionId())) this.postPositionId.set('');
      } else {
        this.archivedHiring.update((page) => page && {
          ...page,
          drafts: page.drafts.filter(({ id }) => id !== updated.id),
        });
        this.drafts.update((rows) => [updated, ...rows.filter(({ id }) => id !== updated.id)].slice(0, 25));
      }
      this.notice.set(archived ? 'Hiring draft archived.' : 'Hiring draft restored.');
    });
  }

  protected filterPostDrafts(positionId: string): void {
    this.postPositionId.set(positionId);
    this.confirmHiringPost.set(false);
  }

  protected toggleHiringDraft(id: string, checked: boolean): void {
    this.checkedHiringIds.update((ids) => {
      const next = new Set(ids);
      if (checked) next.add(id);
      else next.delete(id);
      return next;
    });
    this.confirmHiringPost.set(false);
  }

  protected publishHiringDrafts(): void {
    const drafts = this.checkedHiringDrafts();
    const page = this.hiringFacebookPage();
    if (this.busy() || !this.confirmHiringPost() || !page || !drafts.length || this.draftDirty()) return;
    this.confirmHiringPost.set(false);
    this.hiringPostErrors.set({});
    const request = from(drafts).pipe(
      concatMap((draft) => this.api.post<Draft>(`marketing/drafts/${draft.id}/publish-hiring`, { page_id: page }).pipe(
        map((updated) => {
          this.drafts.update((rows) => rows.map((row) => row.id === updated.id ? updated : row));
          if (this.selection()?.id === updated.id) this.select(updated);
          return updated.review_status === 'published';
        }),
        catchError((response: HttpErrorResponse) => {
          const message = response.error?.message ?? 'Delivery is unconfirmed. Check Facebook before trying again.';
          this.hiringPostErrors.update((errors) => ({ ...errors, [draft.id]: message }));
          return of(false);
        }),
      )),
      toArray(),
    );
    this.request('publish', request, (results) => {
      this.checkedHiringIds.set(new Set());
      const posted = results.filter(Boolean).length;
      if (posted) this.notice.set(`${posted} hiring ${posted === 1 ? 'draft' : 'drafts'} published to Facebook.`);
      if (posted < results.length) this.error.set(`${results.length - posted} could not be confirmed. Check the draft statuses below.`);
    });
  }

  private draftMatchesPosition(draft: Draft, position: { id: string; name: string }): boolean {
    const hiring = draft.content.hiring;
    if (!hiring) return false;
    if (hiring.positions?.length) return hiring.positions.some(({ id }) => id === position.id);
    return hiring.position_id ? hiring.position_id === position.id : draft.topic === position.name;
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
    if (this.busy() || !selected || selected.review_status || !content || !this.draftReady() || !this.draftDirty()) return;
    const path = `marketing/drafts/${selected.id}`;
    const image = this.imageEdit();
    let request: Observable<Draft>;
    if (image === null) {
      request = this.api.put<Draft>(path, content);
    } else {
      const form = new FormData();
      form.append('_method', 'PUT');
      for (const [key, value] of Object.entries(content)) {
        if (typeof value === 'string') form.append(key, value);
      }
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
