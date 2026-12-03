import {
  AfterViewInit,
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  OnChanges,
  OnDestroy,
  computed,
  input,
  viewChild,
} from '@angular/core';
import * as L from 'leaflet';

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
    <div #canvas role="region" aria-label="Map of delivery stores"
      class="isolate h-[min(56vh,480px)] min-h-64 w-full overflow-hidden rounded-card border border-cr-line"></div>
  `,
})
export class StoreMap implements AfterViewInit, OnChanges, OnDestroy {
  readonly stores = input.required<readonly DeliveryStore[]>();
  private readonly canvas = viewChild.required<ElementRef<HTMLDivElement>>('canvas');

  protected readonly pinnedStores = computed(() => this.stores().filter((store): store is PinnedStore =>
    store.latitude !== null && Number.isFinite(store.latitude) && Math.abs(store.latitude) <= 90
    && store.longitude !== null && Number.isFinite(store.longitude) && Math.abs(store.longitude) <= 180,
  ));

  private map?: L.Map;
  private markers?: L.LayerGroup;
  private readonly pin = new L.Icon.Default({ imagePath: 'leaflet/' });

  ngAfterViewInit(): void {
    this.map = L.map(this.canvas().nativeElement, { scrollWheelZoom: false })
      .setView([8.4856, 124.5808], 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>',
    }).addTo(this.map);
    this.markers = L.layerGroup().addTo(this.map);
    this.renderMarkers();
  }

  ngOnChanges(): void {
    if (this.map) this.renderMarkers();
  }

  ngOnDestroy(): void {
    this.map?.remove();
  }

  private renderMarkers(): void {
    if (!this.map || !this.markers) return;
    this.markers.clearLayers();
    const byPoint = new Map<string, PinnedStore[]>();
    for (const store of this.pinnedStores()) {
      const key = `${store.latitude},${store.longitude}`;
      const stores = byPoint.get(key) ?? [];
      stores.push(store);
      byPoint.set(key, stores);
    }
    const bounds = L.latLngBounds([]);

    for (const stores of byPoint.values()) {
      const point = L.latLng(stores[0].latitude, stores[0].longitude);
      const title = stores.length === 1 ? this.storeLabel(stores[0]) : `${stores.length} stores at this location`;
      L.marker(point, { icon: this.pin, title, alt: title })
        .bindPopup(this.popup(stores))
        .addTo(this.markers);
      bounds.extend(point);
    }

    if (bounds.isValid()) this.map.fitBounds(bounds, { maxZoom: 15, padding: [24, 24] });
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
