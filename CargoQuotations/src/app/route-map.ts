import {
  AfterViewInit, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, OnChanges, OnDestroy, SimpleChanges,
  inject, input, output, signal, viewChild,
} from '@angular/core';
import { RoutePoint } from '../../../shared/quotations/road-route';
import { NamedRoutePoint, RouteMapLibraries, RoutePricing } from './route-pricing';

export interface RouteMapPin {
  point: NamedRoutePoint;
  label: string;
  glyph: string;
}

@Component({
  selector: 'app-trucking-route-map',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="route-map">
      <label>Search for {{ activeLabel() }}
        <div class="route-search">
          <input #term type="search" placeholder="Address or place" maxlength="160"
            (keydown.enter)="search(term.value, $event)" (input)="clearSearch()">
          <button type="button" class="button secondary" [disabled]="searching()" (click)="search(term.value)">Search</button>
        </div>
      </label>
      @if (results().length) {
        <ul class="route-search-results" aria-label="Map search results">
          @for (place of results(); track $index) {
            <li><button type="button" class="button subtle" (click)="select(place)">{{ place.place }}</button></li>
          }
        </ul>
      }
      @if (searchMessage()) { <p role="status" class="muted">{{ searchMessage() }}</p> }
      <p class="muted">Click the map to pin {{ activeLabel() }}.</p>
      <div class="route-canvas-wrap">
        <div class="route-canvas" #canvas role="region" aria-label="Trucking route map"></div>
        @if (loading() || failed() || mapsAuthenticationFailed()) {
          <div class="route-map-status">
            @if (failed() || mapsAuthenticationFailed()) {
              <p role="status">The map is unavailable.</p>
              @if (!mapsAuthenticationFailed()) {
                <button type="button" class="button secondary" (click)="initialize()">Retry map</button>
              }
            } @else {
              <p role="status">Loading the map…</p>
            }
          </div>
        }
      </div>
    </div>
  `,
})
export class RouteMap implements AfterViewInit, OnChanges, OnDestroy {
  readonly pins = input.required<RouteMapPin[]>();
  readonly path = input.required<RoutePoint[]>();
  readonly activeLabel = input.required<string>();
  readonly activeId = input.required<number>();
  readonly picked = output<NamedRoutePoint>();

  private readonly api = inject(RoutePricing);
  private readonly destroy = inject(DestroyRef);
  private readonly canvas = viewChild.required<ElementRef<HTMLDivElement>>('canvas');
  protected readonly results = signal<NamedRoutePoint[]>([]);
  protected readonly loading = signal(true);
  protected readonly failed = signal(false);
  protected readonly searching = signal(false);
  protected readonly searchMessage = signal('');
  protected readonly mapsAuthenticationFailed = this.api.authenticationFailed;

  private map?: google.maps.Map;
  private libraries?: RouteMapLibraries;
  private markers: google.maps.marker.AdvancedMarkerElement[] = [];
  private line?: google.maps.Polyline;
  private click?: google.maps.MapsEventListener;
  private searchVersion = 0;
  private drawnPath?: RoutePoint[];

  ngAfterViewInit(): void {
    void this.initialize();
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['activeId']) this.clearSearch();
    this.render();
  }

  ngOnDestroy(): void {
    this.clearMap();
    this.click?.remove();
    this.map?.unbindAll();
  }

  protected async initialize(): Promise<void> {
    this.loading.set(true);
    this.failed.set(false);
    try {
      const libraries = await this.api.loadMap();
      if (this.destroy.destroyed) return;
      this.libraries = libraries;
      this.map = new libraries.maps.Map(this.canvas().nativeElement, {
        mapId: libraries.mapId,
        center: this.pins()[0]?.point ?? { lat: 8.4856, lng: 124.5808 },
        zoom: 13,
        gestureHandling: 'cooperative',
        clickableIcons: false,
        streetViewControl: false,
        mapTypeControl: false,
      });
      this.click = this.map.addListener('click', (event: google.maps.MapMouseEvent) => {
        const point = event.latLng?.toJSON();
        if (point) this.select({ ...point, place: `${point.lat.toFixed(5)}, ${point.lng.toFixed(5)}` });
      });
      this.render();
    } catch {
      if (!this.destroy.destroyed) this.failed.set(true);
    } finally {
      if (!this.destroy.destroyed) this.loading.set(false);
    }
  }

  protected async search(term: string, event?: Event): Promise<void> {
    event?.preventDefault();
    if (this.searching()) return;
    this.clearSearch();
    const query = term.trim();
    if (query.length < 3) {
      this.searchMessage.set('Enter at least three characters.');
      return;
    }
    const version = this.searchVersion;
    const stop = this.activeId();
    this.searching.set(true);
    try {
      const results = await this.api.search(query, this.map?.getBounds());
      if (this.destroy.destroyed || version !== this.searchVersion || stop !== this.activeId()) return;
      this.results.set(results);
      if (!results.length) this.searchMessage.set('No places found. Try a nearby landmark or click the map.');
    } catch {
      if (!this.destroy.destroyed && version === this.searchVersion && stop === this.activeId()) {
        this.searchMessage.set('Place search is unavailable. Click the map to pick this stop.');
      }
    } finally {
      if (!this.destroy.destroyed && version === this.searchVersion) this.searching.set(false);
    }
  }

  protected select(point: NamedRoutePoint): void {
    this.clearSearch();
    this.map?.panTo(point);
    this.picked.emit(point);
  }

  protected clearSearch(): void {
    this.searchVersion++;
    this.searching.set(false);
    this.searchMessage.set('');
    this.results.set([]);
  }

  private render(): void {
    const { map, libraries } = this;
    if (!map || !libraries) return;
    this.clearMap();
    const pins = this.pins();
    this.markers = pins.map(({ point, label, glyph }) => {
      const marker = new libraries.marker.AdvancedMarkerElement({ map, position: point, title: label });
      marker.append(new libraries.marker.PinElement({ glyphText: glyph, glyphColor: '#fff', background: '#15599c' }));
      return marker;
    });
    const path = this.path();
    if (path.length >= 2) {
      this.line = new libraries.maps.Polyline({ map, path, strokeColor: '#15599c', strokeWeight: 5, clickable: false });
      if (path !== this.drawnPath) {
        const bounds = new libraries.core.LatLngBounds();
        for (const point of path) bounds.extend(point);
        for (const pin of pins) bounds.extend(pin.point);
        map.fitBounds(bounds, 32);
      }
    }
    this.drawnPath = path;
  }

  private clearMap(): void {
    this.line?.setMap(null);
    this.line = undefined;
    for (const marker of this.markers) marker.map = null;
    this.markers = [];
  }
}
