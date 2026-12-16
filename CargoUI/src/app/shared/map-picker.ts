import {
  AfterViewInit,
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  OnDestroy,
  computed,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { EMPTY, Subject, catchError, of, switchMap, timer } from 'rxjs';

import { GeoPoint } from '../models/geo/geo.model';
import { GeoService } from '../services/geo/geo.service';
import { DEFAULT_MAP_CENTER, GoogleMapsService } from '../services/geo/google-maps.service';
import { PlaceSearchResults, PlaceSearchService, PlaceSuggestion } from '../services/geo/place-search.service';
import { Icon } from './icon';

@Component({
  selector: 'app-map-picker',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  providers: [PlaceSearchService],
  template: `
    <div class="flex flex-col gap-3">
      <label class="relative flex items-center">
        <span class="sr-only">Search for a place</span>
        <app-icon
          name="search"
          [size]="16"
          class="pointer-events-none absolute left-3 text-cr-ink-muted" />
        <input
          type="search"
          [value]="term()"
          (input)="onSearch($any($event.target).value)"
          (keydown.enter)="chooseFirst($event)"
          placeholder="Search a business, address or landmark…"
          class="h-10 w-full rounded-control border border-cr-line bg-cr-surface pr-3 pl-9 text-[14px] placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none" />
      </label>

      @if (results(); as matches) {
        @if (matches.suggestions.length > 0) {
          <div class="rounded-control border border-cr-line">
            <ul aria-label="Place suggestions" class="max-h-40 divide-y divide-cr-line/70 overflow-y-auto">
              @for (result of matches.suggestions; track result.id) {
                <li>
                  <button
                    type="button"
                    class="flex w-full flex-col items-start gap-0.5 px-3 py-2 text-left transition-colors hover:bg-cr-tint"
                    (click)="choose(result)">
                    <span class="text-[13px] font-semibold">{{ result.place }}</span>
                    @if (result.detail) {
                      <span class="text-[12px] text-cr-ink-muted">{{ result.detail }}</span>
                    }
                  </button>
                </li>
              }
            </ul>
            <p class="border-t border-cr-line px-3 py-1 text-right text-xs text-cr-ink-muted">{{ matches.source }}</p>
          </div>
        } @else {
          <p role="status" class="text-xs text-cr-ink-muted">No places found. Try adding the city or a nearby landmark.</p>
        }
      } @else {
        @switch (searchStatus()) {
          @case ('searching') {
            <p role="status" class="text-xs text-cr-ink-muted">Searching…</p>
          }
          @case ('selecting') {
            <p role="status" class="text-xs text-cr-ink-muted">Locating the selected place…</p>
          }
          @case ('failed') {
            <p role="status" class="text-xs text-cr-red">Place search is unavailable. Press Enter to try again.</p>
          }
          @case ('no-location') {
            <p role="status" class="text-xs text-cr-ink-muted">This place has no available pin. Try a nearby address or landmark.</p>
          }
        }
      }

      <div class="relative h-[280px] w-full overflow-hidden rounded-card border border-cr-line">
        <div #canvas class="absolute inset-0" role="region"
          aria-label="Google Maps. Click to place the pin, or use the search box above."></div>
        @if (mapUnavailable() || loadingMap()) {
          <p role="status" class="absolute inset-0 grid place-items-center bg-cr-tint px-4 text-center text-sm text-cr-ink-muted">
            {{ mapUnavailable() ? 'Google Maps is unavailable. Use the search box to pin a location.' : 'Loading Google Maps…' }}
          </p>
        }
      </div>

      <div class="flex items-center gap-2">
        <app-icon name="map-pin" [size]="14" class="flex-none text-cr-blue" />
        @if (picked(); as point) {
          <p class="min-w-0 flex-1 truncate text-[13px]">
            @if (point.place) {
              <span class="font-semibold">{{ point.place }}</span>
            } @else if (resolving()) {
              <span class="text-cr-ink-muted italic">Looking up the place name…</span>
            } @else {
              <span class="text-cr-ink-muted">Unnamed point</span>
            }
            <span class="cr-num ml-2 text-cr-ink-muted">
              {{ point.lat.toFixed(5) }}, {{ point.lng.toFixed(5) }}
            </span>
          </p>
          <button
            type="button"
            class="flex-none rounded-control px-2 py-1 text-[12px] font-semibold text-cr-red transition-colors hover:bg-cr-red-bg"
            (click)="clear()">
            Clear
          </button>
        } @else {
          <p class="flex-1 text-[13px] text-cr-ink-muted">
            {{ mapUnavailable() ? 'Nothing pinned yet. Search above.' : 'Nothing pinned yet. Search above or click the map.' }}
          </p>
        }
      </div>
      <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer"
        class="self-end text-[11px] text-cr-ink-muted hover:underline">Location data © OpenStreetMap contributors</a>
    </div>
  `,
})
export class MapPicker implements AfterViewInit, OnDestroy {
  private readonly geo = inject(GeoService);
  private readonly googleMaps = inject(GoogleMapsService);
  private readonly placeSearch = inject(PlaceSearchService);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly resolving = signal(false);

  readonly value = input<GeoPoint | null>(null);
  readonly refreshNameOnMove = input(false);

  readonly changed = output<GeoPoint | null>();

  private readonly canvas = viewChild.required<ElementRef<HTMLElement>>('canvas');

  protected readonly term = signal('');
  protected readonly results = signal<PlaceSearchResults | null>(null);
  protected readonly searchStatus = signal<'idle' | 'searching' | 'selecting' | 'failed' | 'no-location'>('idle');
  protected readonly picked = signal<GeoPoint | null>(null);
  protected readonly loadingMap = signal(true);
  private readonly mapLoadFailed = signal(false);
  protected readonly mapUnavailable = computed(() => this.mapLoadFailed() || this.googleMaps.authenticationFailed());

  private map?: google.maps.Map;
  private marker?: google.maps.marker.AdvancedMarkerElement;
  private markerClass?: typeof google.maps.marker.AdvancedMarkerElement;
  private mapClick?: google.maps.MapsEventListener;

  private readonly terms = new Subject<string>();
  private selectionRequest = 0;

  constructor() {
    this.terms
      .pipe(
        switchMap((term) => term.length < 3 ? EMPTY : timer(350).pipe(
          switchMap(() => this.placeSearch.search(term, this.map?.getBounds())),
          catchError(() => of(null)),
        )),
        takeUntilDestroyed(),
      )
      .subscribe((results) => {
        this.results.set(results);
        this.searchStatus.set(results ? 'idle' : 'failed');
      });
  }

  async ngAfterViewInit(): Promise<void> {
    this.picked.set(this.value());

    try {
      const { Map, AdvancedMarkerElement, mapId } = await this.googleMaps.load();
      if (this.destroyRef.destroyed) return;

      const point = this.picked();
      this.markerClass = AdvancedMarkerElement;
      this.map = new Map(this.canvas().nativeElement, {
        mapId,
        center: point ? { lat: point.lat, lng: point.lng } : DEFAULT_MAP_CENTER,
        zoom: 13,
        gestureHandling: 'cooperative',
        clickableIcons: false,
        streetViewControl: false,
        mapTypeControl: false,
      });
      this.mapClick = this.map.addListener('click', (event: google.maps.MapMouseEvent) => {
        const position = event.latLng?.toJSON();
        if (position) this.dropPin(position.lat, position.lng);
      });
      if (point) this.placeMarker(point.lat, point.lng);
    } catch {
      if (!this.destroyRef.destroyed) this.mapLoadFailed.set(true);
    } finally {
      if (!this.destroyRef.destroyed) this.loadingMap.set(false);
    }
  }

  ngOnDestroy(): void {
    this.mapClick?.remove();
    this.removeMarker();
    this.map?.unbindAll();
  }

  protected onSearch(term: string): void {
    const query = term.trim();
    this.selectionRequest++;
    this.term.set(term);
    this.results.set(null);
    this.searchStatus.set(query.length >= 3 ? 'searching' : 'idle');
    if (query.length < 3) this.placeSearch.resetSession();
    this.terms.next(query);
  }

  protected chooseFirst(event: Event): void {
    event.preventDefault();
    const first = this.results()?.suggestions[0];
    if (first) {
      void this.choose(first);
    } else if (this.searchStatus() === 'failed') {
      this.onSearch(this.term());
    }
  }

  protected async choose(result: PlaceSuggestion): Promise<void> {
    this.resetSearch();
    const request = this.selectionRequest;
    this.searchStatus.set('selecting');
    let point: GeoPoint | null;
    try {
      point = await result.resolve();
    } catch {
      if (request === this.selectionRequest && !this.destroyRef.destroyed) this.searchStatus.set('failed');
      return;
    }

    if (request !== this.selectionRequest || this.destroyRef.destroyed) return;
    if (!point) {
      this.searchStatus.set('no-location');
      return;
    }

    this.searchStatus.set('idle');
    this.term.set(point.place);
    this.resolving.set(false);

    this.map?.setCenter({ lat: point.lat, lng: point.lng });
    this.map?.setZoom(14);
    this.placeMarker(point.lat, point.lng);
    this.commit(point);
  }

  protected clear(): void {
    this.resetSearch();
    this.picked.set(null);
    this.term.set('');
    this.resolving.set(false);

    this.removeMarker();

    this.changed.emit(null);
  }

  private dropPin(lat: number, lng: number): void {
    this.resetSearch();
    this.placeMarker(lat, lng);

    const known = this.refreshNameOnMove() ? '' : this.picked()?.place.trim() ?? '';

    this.commit({ place: known, lat, lng });
    this.resolving.set(known === '');

    this.geo
      .reverse(lat, lng)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe((point) => {
        const picked = this.picked();
        if (picked?.lat !== lat || picked.lng !== lng) return;
        this.resolving.set(false);
        this.commit({
          place: known || point?.place || this.coordinateLabel(lat, lng),
          lat,
          lng,
        });
      });
  }

  private coordinateLabel(lat: number, lng: number): string {
    return `${lat.toFixed(5)}, ${lng.toFixed(5)}`;
  }

  private resetSearch(): void {
    this.selectionRequest++;
    this.terms.next('');
    this.placeSearch.resetSession();
    this.results.set(null);
    this.searchStatus.set('idle');
  }

  private placeMarker(lat: number, lng: number): void {
    if (!this.map || !this.markerClass) return;

    const position = { lat, lng };
    if (!this.marker) {
      this.marker = new this.markerClass({
        map: this.map, position, title: 'Selected location', gmpDraggable: true,
      });

      this.marker.addEventListener('gmp-dragend', this.onMarkerDrag);
      return;
    }

    this.marker.position = position;
  }

  private removeMarker(): void {
    if (this.marker) {
      this.marker.removeEventListener('gmp-dragend', this.onMarkerDrag);
      this.marker.map = null;
      this.marker = undefined;
    }
  }

  private readonly onMarkerDrag = (): void => {
    const position = this.marker?.position;
    if (!position) return;

    const known = this.picked()?.place.trim() ?? '';
    if (this.refreshNameOnMove() || known === '') {
      this.dropPin(position.lat, position.lng);
      return;
    }

    this.commit({ place: known, lat: position.lat, lng: position.lng });
  };

  private commit(point: GeoPoint): void {
    this.picked.set(point);
    this.changed.emit(point);
  }
}
