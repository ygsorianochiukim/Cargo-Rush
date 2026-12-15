import { Injectable, inject } from '@angular/core';
import { Observable, catchError, defer, map } from 'rxjs';

import { GeoPoint } from '../../models/geo/geo.model';
import { GeoService } from './geo.service';
import { DEFAULT_MAP_CENTER, GoogleMapsService } from './google-maps.service';

export interface PlaceSuggestion {
  id: string;
  place: string;
  detail: string;
  resolve(): Promise<GeoPoint | null>;
}

export interface PlaceSearchResults {
  source: 'Google Maps' | 'OpenStreetMap';
  suggestions: PlaceSuggestion[];
}

@Injectable()
export class PlaceSearchService {
  private readonly googleMaps = inject(GoogleMapsService);
  private readonly geo = inject(GeoService);
  private session: { token?: google.maps.places.AutocompleteSessionToken } = {};

  search(input: string, bounds?: google.maps.LatLngBounds): Observable<PlaceSearchResults> {
    return defer(() => this.searchGoogle(input, bounds)).pipe(
      catchError(() => this.geo.search(input).pipe(
        map((matches): PlaceSearchResults => ({
          source: 'OpenStreetMap',
          suggestions: matches.map(({ id, detail, ...point }) => ({
            id, detail, place: point.place, resolve: async () => point,
          })),
        })),
      )),
    );
  }

  resetSession(): void {
    this.session = {};
  }

  private async searchGoogle(input: string, bounds?: google.maps.LatLngBounds): Promise<PlaceSearchResults> {
    const session = this.session;
    const { AutocompleteSessionToken, AutocompleteSuggestion } = await this.googleMaps.loadPlaces();
    const { suggestions } = await AutocompleteSuggestion.fetchAutocompleteSuggestions({
      input,
      region: 'ph',
      includedRegionCodes: ['ph'],
      locationBias: bounds ?? { center: DEFAULT_MAP_CENTER, radius: 50_000 },
      sessionToken: session.token ??= new AutocompleteSessionToken(),
    });

    return {
      source: 'Google Maps',
      suggestions: suggestions.flatMap(({ placePrediction: prediction }) => {
        if (!prediction) return [];

        const name = prediction.mainText?.text || prediction.text.text;
        return [{
          id: prediction.placeId,
          place: name,
          detail: prediction.secondaryText?.text ?? '',
          resolve: async () => {
            const place = prediction.toPlace();
            await place.fetchFields({ fields: ['location'] });

            return place.location ? { ...place.location.toJSON(), place: name } : null;
          },
        }];
      }),
    };
  }
}
