import { DOCUMENT, Injectable, inject, signal } from '@angular/core';
import { importLibrary, setOptions } from '@googlemaps/js-api-loader';
import { firstValueFrom } from 'rxjs';

import { ApiService } from '../shared/api.service';

interface BrowserMapConfig {
  api_key: string;
  map_id: string;
}

export interface GoogleMapLibraries {
  Map: typeof google.maps.Map;
  InfoWindow: typeof google.maps.InfoWindow;
  Polyline: typeof google.maps.Polyline;
  LatLngBounds: typeof google.maps.LatLngBounds;
  AdvancedMarkerElement: typeof google.maps.marker.AdvancedMarkerElement;
  mapId: string;
}

export const DEFAULT_MAP_CENTER = { lat: 8.4856, lng: 124.5808 };

@Injectable({ providedIn: 'root' })
export class GoogleMapsService {
  private readonly api = inject(ApiService);
  private readonly document = inject(DOCUMENT);
  private loaded?: Promise<GoogleMapLibraries>;
  private readonly authFailed = signal(false);
  readonly authenticationFailed = this.authFailed.asReadonly();

  load(): Promise<GoogleMapLibraries> {
    return this.loaded ??= this.initialize().catch((error: unknown) => {
      this.loaded = undefined;
      throw error;
    });
  }

  async loadPlaces(): Promise<google.maps.PlacesLibrary> {
    await this.load();
    if (this.authenticationFailed()) throw new Error('Google Maps authorization failed.');

    return importLibrary('places');
  }

  async loadRoutes(): Promise<google.maps.RoutesLibrary> {
    await this.load();
    if (this.authenticationFailed()) throw new Error('Google Maps authorization failed.');

    return importLibrary('routes');
  }

  private async initialize(): Promise<GoogleMapLibraries> {
    const config = await firstValueFrom(this.api.get<BrowserMapConfig | null>('maps/config'));
    if (!config) throw new Error('Google Maps is not configured.');

    const browser = this.document.defaultView as (Window & { gm_authFailure?: () => void }) | null;
    if (browser) browser.gm_authFailure = () => this.authFailed.set(true);

    setOptions({ key: config.api_key, v: 'weekly' });
    const [{ Map, InfoWindow, Polyline }, { AdvancedMarkerElement }, { LatLngBounds }] = await Promise.all([
      importLibrary('maps'),
      importLibrary('marker'),
      importLibrary('core'),
    ]);

    return { Map, InfoWindow, Polyline, LatLngBounds, AdvancedMarkerElement, mapId: config.map_id };
  }
}
