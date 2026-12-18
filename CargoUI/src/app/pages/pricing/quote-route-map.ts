import {
  AfterViewInit,
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  OnChanges,
  OnDestroy,
  computed,
  inject,
  input,
  signal,
  viewChild,
} from '@angular/core';

import { Coordinates } from '../../models/geo/geo.model';
import { QuoteRoutePins } from '../../models/pricing/pricing.model';
import { GoogleMapLibraries, GoogleMapsService } from '../../services/geo/google-maps.service';

@Component({
  selector: 'app-quote-route-map',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="relative isolate h-72 overflow-hidden rounded-control border border-cr-line">
      <div #canvas class="absolute inset-0" role="region" aria-label="Map of the pickup and delivery route"></div>
      @if (failed() || loading()) {
        <p class="absolute inset-0 grid place-items-center bg-cr-tint text-sm text-cr-ink-muted" role="status">
          {{ failed() ? 'The map could not load.' : 'Loading Google Maps…' }}
        </p>
      }
    </div>
  `,
})
export class QuoteRouteMap implements AfterViewInit, OnChanges, OnDestroy {
  readonly pins = input.required<QuoteRoutePins>();
  readonly path = input.required<Coordinates[]>();
  readonly dropOffs = input<Coordinates[]>([]);

  private readonly googleMaps = inject(GoogleMapsService);
  private readonly destroy = inject(DestroyRef);
  private readonly canvas = viewChild.required<ElementRef<HTMLDivElement>>('canvas');
  private readonly loadFailed = signal(false);
  protected readonly loading = signal(true);
  protected readonly failed = computed(() => this.loadFailed() || this.googleMaps.authenticationFailed());

  private map?: google.maps.Map;
  private libraries?: GoogleMapLibraries;
  private line?: google.maps.Polyline;
  private markers: google.maps.marker.AdvancedMarkerElement[] = [];

  async ngAfterViewInit(): Promise<void> {
    try {
      const libraries = await this.googleMaps.load();
      if (this.destroy.destroyed) return;

      this.libraries = libraries;
      this.map = new libraries.Map(this.canvas().nativeElement, {
        mapId: libraries.mapId,
        center: this.pins().origin,
        zoom: 12,
        gestureHandling: 'cooperative',
        streetViewControl: false,
        mapTypeControl: false,
      });
      this.render();
    } catch {
      if (!this.destroy.destroyed) this.loadFailed.set(true);
    } finally {
      if (!this.destroy.destroyed) this.loading.set(false);
    }
  }

  ngOnChanges(): void {
    this.render();
  }

  ngOnDestroy(): void {
    this.clearOverlays();
    this.map?.unbindAll();
  }

  private render(): void {
    const { map, libraries } = this;
    if (!map || !libraries) return;
    this.clearOverlays();

    const { origin, destination } = this.pins();
    const path = this.path();
    const dropOffs = this.dropOffs();
    const stops = dropOffs.length ? dropOffs : [destination];
    this.markers = [
      new libraries.AdvancedMarkerElement({ map, position: origin, title: dropOffs.length ? 'Starting point' : 'Pickup' }),
      ...stops.map((position, index) => new libraries.AdvancedMarkerElement({
        map, position, title: dropOffs.length ? `Drop-off ${index + 1}` : 'Delivery',
      })),
    ];
    if (path.length >= 2) {
      this.line = new libraries.Polyline({ map, path, strokeColor: '#15599c', strokeWeight: 5, clickable: false });
    }

    const bounds = new libraries.LatLngBounds().extend(origin);
    for (const stop of stops) bounds.extend(stop);
    for (const point of path) bounds.extend(point);
    map.fitBounds(bounds, 36);
  }

  private clearOverlays(): void {
    this.line?.setMap(null);
    this.line = undefined;
    for (const marker of this.markers) marker.map = null;
    this.markers = [];
  }
}
