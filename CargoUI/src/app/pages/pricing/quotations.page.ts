import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { catchError, forkJoin, of, Subscription } from 'rxjs';

import { TripLocation } from '../../models/geo/geo.model';
import { PricingZone, QuoteBreakdown, QuoteRequest, TruckCategory, TruckSize, pricingZonesForClass } from '../../models/pricing/pricing.model';
import { IdentityService } from '../../services/identity/identity.service';
import { PricingService, RateCardService } from '../../services/pricing/pricing.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { LocationField } from '../../shared/location-field';
import { ErrorState, SkeletonRows } from '../../shared/states';

type QuotationTab = 'quote' | 'settings';

@Component({
  selector: 'app-quotations',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Card, ErrorState, Field, LocationField, ReactiveFormsModule, RouterLink, SkeletonRows],
  templateUrl: './quotations.page.html',
})
export class QuotationsPage {
  private readonly pricingApi = inject(PricingService);
  private readonly rateCard = inject(RateCardService);
  private readonly fb = inject(FormBuilder);
  private readonly destroy = inject(DestroyRef);
  private readonly identity = inject(IdentityService);
  private quoteRequest?: Subscription;

  protected readonly fmt = fmt;
  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink focus:border-cr-blue focus:outline-none';

  protected readonly options = signal<{
    categories: TruckCategory[];
    sizes: TruckSize[];
    cardCbm: number;
    currency: string;
  } | null>(null);
  protected readonly loadError = signal(false);
  protected readonly zones = signal<PricingZone[] | null>(null);
  protected readonly zoneLoadError = signal(false);
  protected readonly quote = signal<QuoteBreakdown | null>(null);
  protected readonly quoting = signal(false);
  protected readonly quoteError = signal('');
  protected readonly distanceMode = signal<'map' | 'manual'>('map');
  protected readonly pickup = signal<TripLocation>({ place: '', lat: null, lng: null });
  protected readonly delivery = signal<TripLocation>({ place: '', lat: null, lng: null });
  protected readonly canEditSettings = computed(() => this.identity.can('pricing.manage'));
  protected readonly activeTab = signal<QuotationTab>('quote');
  protected readonly settingsLoaded = signal(false);
  protected readonly settingsLoading = signal(false);
  protected readonly settingsSaving = signal(false);
  protected readonly settingsError = signal('');
  protected readonly settingsSaved = signal(false);
  protected readonly cardDefault = 'rate-card-default';

  protected readonly settingsForm = this.fb.group({ dropRate: [null as number | null] });

  protected readonly previewForm = this.fb.group({
    distance_km: [null as number | null],
    weight_kg: [null as number | null],
    truck_category_id: [''],
    truck_size_id: [''],
    drop_count: [1],
    pricing_zone_id: [''],
  });

  private readonly truckClass = toSignal(this.previewForm.controls.truck_category_id.valueChanges, { initialValue: '' });
  protected readonly selectableZones = computed(() => pricingZonesForClass(this.zones() ?? [], this.truckClass()));

  constructor() {
    this.loadOptions();
    this.loadZones();
    this.previewForm.controls.truck_category_id.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => {
      const zone = this.previewForm.controls.pricing_zone_id;
      if (zone.value && this.zones() && !this.selectableZones().some((option) => option.id === zone.value)) {
        zone.setValue('', { emitEvent: false });
      }
    });
    this.previewForm.valueChanges.pipe(takeUntilDestroyed()).subscribe(() => this.clearQuote());
  }

  protected loadOptions(): void {
    this.loadError.set(false);
    forkJoin({
      categories: this.rateCard.truckCategories(true),
      sizes: this.rateCard.truckSizes(true),
      diesel: this.pricingApi.diesel().pipe(catchError(() => of(null))),
    }).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: ({ categories, sizes, diesel }) => this.options.set({
        categories: categories.data,
        sizes: sizes.data,
        cardCbm: diesel?.card_cbm ?? 28,
        currency: diesel?.currency ?? 'PHP',
      }),
      error: () => this.loadError.set(true),
    });
  }

  protected loadZones(): void {
    this.zoneLoadError.set(false);
    allPages((query) => this.pricingApi.list({ ...query, status: 'active' }))
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: (zones) => this.zones.set(zones),
        error: () => this.zoneLoadError.set(true),
      });
  }

  protected changeDistanceMode(mode: 'map' | 'manual'): void {
    this.distanceMode.set(mode);
    if (mode === 'map') {
      const { truck_category_id, truck_size_id } = this.previewForm.controls;
      if (truck_category_id.value === this.cardDefault) truck_category_id.setValue('');
      if (truck_size_id.value === this.cardDefault) truck_size_id.setValue('', { emitEvent: false });
    }
    this.clearQuote();
  }

  protected selectTab(tab: QuotationTab): void {
    this.activeTab.set(tab);
    if (tab === 'settings' && !this.settingsLoaded()) this.loadSettings();
  }

  protected navigateTabs(event: KeyboardEvent, quoteTab: HTMLButtonElement, settingsTab: HTMLButtonElement): void {
    let tab: QuotationTab;
    switch (event.key) {
      case 'ArrowLeft':
      case 'ArrowRight':
        tab = this.activeTab() === 'quote' ? 'settings' : 'quote';
        break;
      case 'Home':
        tab = 'quote';
        break;
      case 'End':
        tab = 'settings';
        break;
      default:
        return;
    }

    event.preventDefault();
    this.selectTab(tab);
    (tab === 'quote' ? quoteTab : settingsTab).focus();
  }

  protected loadSettings(): void {
    if (this.settingsLoading()) return;
    this.settingsLoading.set(true);
    this.settingsLoaded.set(false);
    this.settingsError.set('');
    this.settingsSaved.set(false);
    this.settingsForm.reset();

    this.pricingApi.quoteSettings().pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: ({ additional_drop_cents }) => {
        this.settingsForm.reset({ dropRate: additional_drop_cents / 100 });
        this.settingsLoaded.set(true);
        this.settingsLoading.set(false);
      },
      error: () => {
        this.settingsError.set('Could not load quote settings.');
        this.settingsLoading.set(false);
      },
    });
  }

  protected saveSettings(): void {
    if (this.settingsSaving() || this.settingsLoading()) return;
    const { dropRate } = this.settingsForm.getRawValue();
    const cents = Math.round((dropRate ?? 0) * 100);
    this.settingsSaved.set(false);
    if (dropRate === null || !Number.isFinite(dropRate) || dropRate < 0 || dropRate > 1_000_000
      || Math.abs(dropRate * 100 - cents) > 0.000001) {
      this.settingsError.set('Enter a rate from 0 to 1,000,000 with up to two decimal places.');
      return;
    }

    this.settingsError.set('');
    this.settingsSaving.set(true);
    this.pricingApi.saveQuoteSettings({ additional_drop_cents: cents })
      .pipe(takeUntilDestroyed(this.destroy)).subscribe({
        next: ({ additional_drop_cents }) => {
          this.settingsForm.reset({ dropRate: additional_drop_cents / 100 });
          this.settingsSaving.set(false);
          this.settingsSaved.set(true);
          this.clearQuote();
        },
        error: (response: HttpErrorResponse) => {
          this.settingsError.set(response.status === 422
            ? response.error?.message ?? 'Check the rate and try again.'
            : 'Could not save the rate. Try again.');
          this.settingsSaving.set(false);
        },
      });
  }

  protected changeLocation(location: 'pickup' | 'delivery', value: TripLocation): void {
    const previous = this[location]();
    this[location].set(value);
    if (previous.lat !== value.lat || previous.lng !== value.lng) this.clearQuote();
  }

  private clearQuote(): void {
    this.quoteRequest?.unsubscribe();
    this.quote.set(null);
    this.quoteError.set('');
    this.quoting.set(false);
  }

  protected preview(): void {
    if (this.quoting()) return;
    const { distance_km, weight_kg, truck_category_id, truck_size_id, drop_count, pricing_zone_id } =
      this.previewForm.getRawValue();
    const payload: QuoteRequest = {
      weight_kg: weight_kg ?? 0,
      truck_category_id: truck_category_id === this.cardDefault ? null : truck_category_id,
      truck_size_id: truck_size_id === this.cardDefault ? null : truck_size_id,
      pricing_zone_id: pricing_zone_id || null,
    };
    if (!Number.isSafeInteger(payload.weight_kg) || (weight_kg ?? 0) < 0) {
      this.quoteError.set('Enter cargo weight as a whole number of kilograms.');
      return;
    }
    if (drop_count === null || !Number.isInteger(drop_count) || drop_count < 1 || drop_count > 1000) {
      this.quoteError.set('Enter a whole number of delivery drops from 1 to 1,000.');
      return;
    }
    payload.drop_count = drop_count;

    if (this.distanceMode() === 'map') {
      const { lat: fromLat, lng: fromLng } = this.pickup();
      const { lat: toLat, lng: toLng } = this.delivery();
      if (fromLat === null || fromLng === null || toLat === null || toLng === null) {
        this.quoteError.set('Pin both pickup and delivery on the map.');
        return;
      }
      if (fromLat === toLat && fromLng === toLng) {
        this.quoteError.set('Choose a delivery location different from pickup.');
        return;
      }
      payload.origin = { lat: fromLat, lng: fromLng };
      payload.destination = { lat: toLat, lng: toLng };
    } else {
      if (distance_km === null || !Number.isFinite(distance_km) || distance_km < 0) {
        this.quoteError.set('Enter a valid distance in kilometres.');
        return;
      }
      payload.distance_km = distance_km;
    }

    if (!truck_category_id || !truck_size_id) {
      this.quoteError.set('Select a vehicle type and truck size.');
      return;
    }

    this.quote.set(null);
    this.quoteError.set('');
    this.quoting.set(true);
    this.quoteRequest = this.pricingApi
      .quote(payload)
      .pipe(takeUntilDestroyed(this.destroy))
      .subscribe({
        next: (breakdown) => {
          this.quote.set(breakdown);
          this.quoting.set(false);
        },
        error: (response: HttpErrorResponse) => {
          this.quoteError.set(response.status === 422
            ? response.error?.message ?? 'Check the route and truck details.'
            : 'Could not calculate the quote. Try again.');
          this.quoting.set(false);
        },
      });
  }

  protected previewIn(zoneId: string): void {
    this.previewForm.controls.pricing_zone_id.setValue(zoneId);
    this.preview();
  }
}
