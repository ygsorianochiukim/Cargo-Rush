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

import { DEFAULT_MAP_CENTER, GoogleMapLibraries, GoogleMapsService } from '../../services/geo/google-maps.service';
import { DeliveryStore } from '../../services/trip/delivery-store.service';

type PinnedStore = DeliveryStore & { latitude: number; longitude: number };

@Component({
  selector: 'app-store-map',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <p class="mb-3 text-[13px] text-cr-ink-muted" role="status">
      {{ pinnedStores().length }} of {{ stores().length }} stores pinned.
      @if (stores().length > 0 && pinnedStores().length < stores().length) {
        Edit a store to add its latitude and longitude.
      }
    </p>
    <div class="relative isolate h-[min(56vh,480px)] min-h-64 w-full overflow-hidden rounded-card border border-cr-line">
      <div #canvas role="region" aria-label="Google Maps view of delivery stores" class="absolute inset-0"></div>
      @if (mapUnavailable() || loadingMap()) {
        <p role="status" class="absolute inset-0 grid place-items-center bg-cr-tint text-center text-sm text-cr-ink-muted">
          {{ mapUnavailable() ? 'Google Maps is unavailable.' : 'Loading Google Maps…' }}
        </p>
      }
    </div>
  `,
})
export class StoreMap implements AfterViewInit, OnChanges, OnDestroy {
  readonly stores = input.required<readonly DeliveryStore[]>();
  private readonly googleMaps = inject(GoogleMapsService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly canvas = viewChild.required<ElementRef<HTMLDivElement>>('canvas');

  protected readonly pinnedStores = computed(() => this.stores().filter((store): store is PinnedStore =>
    store.latitude !== null && Number.isFinite(store.latitude) && Math.abs(store.latitude) <= 90
    && store.longitude !== null && Number.isFinite(store.longitude) && Math.abs(store.longitude) <= 180,
  ));

  protected readonly loadingMap = signal(true);
  private readonly mapLoadFailed = signal(false);
  protected readonly mapUnavailable = computed(() => this.mapLoadFailed() || this.googleMaps.authenticationFailed());

  private map?: google.maps.Map;
  private info?: google.maps.InfoWindow;
  private libraries?: GoogleMapLibraries;
  private readonly markers: google.maps.marker.AdvancedMarkerElement[] = [];
  private fitListener?: google.maps.MapsEventListener;

  async ngAfterViewInit(): Promise<void> {
    try {
      const libraries = await this.googleMaps.load();
      if (this.destroyRef.destroyed) return;

      this.libraries = libraries;
      this.map = new libraries.Map(this.canvas().nativeElement, {
        mapId: libraries.mapId,
        center: DEFAULT_MAP_CENTER,
        zoom: 12,
        gestureHandling: 'cooperative',
        streetViewControl: false,
        mapTypeControl: false,
      });
      this.info = new libraries.InfoWindow();
      this.renderMarkers();
    } catch {
      if (!this.destroyRef.destroyed) this.mapLoadFailed.set(true);
    } finally {
      if (!this.destroyRef.destroyed) this.loadingMap.set(false);
    }
  }

  ngOnChanges(): void {
    if (this.map) this.renderMarkers();
  }

  ngOnDestroy(): void {
    this.clearMarkers();
    this.map?.unbindAll();
  }

  private renderMarkers(): void {
    const { map, info, libraries } = this;
    if (!map || !info || !libraries) return;
    this.clearMarkers();

    const byPoint = new Map<string, PinnedStore[]>();
    for (const store of this.pinnedStores()) {
      const key = `${store.latitude},${store.longitude}`;
      const stores = byPoint.get(key) ?? [];
      stores.push(store);
      byPoint.set(key, stores);
    }
    const bounds = new libraries.LatLngBounds();

    for (const stores of byPoint.values()) {
      const point = { lat: stores[0].latitude, lng: stores[0].longitude };
      const title = stores.length === 1 ? this.storeLabel(stores[0]) : `${stores.length} stores at this location`;
      const marker = new libraries.AdvancedMarkerElement({ map, position: point, title, gmpClickable: true });
      marker.addEventListener('gmp-click', () => {
        info.setContent(this.popup(stores));
        info.open({ map, anchor: marker });
      });
      this.markers.push(marker);
      bounds.extend(point);
    }

    if (byPoint.size === 1) {
      map.setCenter(bounds.getCenter());
      map.setZoom(15);
    } else if (byPoint.size > 1) {
      this.fitListener = map.addListener('idle', () => {
        this.fitListener?.remove();
        if ((map.getZoom() ?? 0) > 15) map.setZoom(15);
      });
      map.fitBounds(bounds, 24);
    }
  }

  private clearMarkers(): void {
    this.fitListener?.remove();
    this.info?.close();
    for (const marker of this.markers) marker.map = null;
    this.markers.length = 0;
  }

  private popup(stores: readonly PinnedStore[]): HTMLElement {
    const document = this.canvas().nativeElement.ownerDocument;
    const list = document.createElement('ul');
    list.className = 'max-h-44 overflow-y-auto';
    for (const store of stores) {
      const item = document.createElement('li');
      item.className = 'py-1';
      item.textContent = this.storeLabel(store);
      list.append(item);
    }
    return list;
  }

  private storeLabel(store: DeliveryStore): string {
    return [store.store_number, store.name].filter(Boolean).join(' · ') || 'Store';
  }
}
