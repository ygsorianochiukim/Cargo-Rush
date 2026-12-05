<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GooglePlacesProspecting
{
    public function search(string $sector, string $region): array
    {
        $key = (string) config('services.marketing.google_places_key');
        abort_if(blank($key), 503, 'Business search needs a Google Places API key.');

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'X-Goog-Api-Key' => $key,
                    'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.googleMapsUri,places.websiteUri,places.attributions',
                ])
                ->withoutRedirecting()->connectTimeout(4)->timeout(12)
                ->post('https://places.googleapis.com/v1/places:searchText', [
                    'textQuery' => "{$sector} in {$region}, Philippines",
                    'regionCode' => 'PH',
                    'languageCode' => 'en',
                    'pageSize' => 15,
                ]);
        } catch (ConnectionException) {
            abort(502, 'Google Places is temporarily unavailable.');
        }

        abort_if($response->status() === 429, 429, 'Google Places reached its search quota. Check the Google Cloud quota or try again later.');
        abort_if(in_array($response->status(), [401, 403], true), 502, 'Google Places denied the request. Check the API key, billing, and API settings.');
        abort_unless($response->successful(), 502, 'Google Places could not complete the search.');

        $results = [];
        foreach ((array) $response->json('places') as $place) {
            $id = data_get($place, 'id');
            $name = data_get($place, 'displayName.text');
            if (! is_string($id) || $id === '' || ! is_string($name) || $name === '') {
                continue;
            }

            $attributions = [];
            foreach ((array) data_get($place, 'attributions') as $attribution) {
                $provider = data_get($attribution, 'provider');
                if (is_string($provider) && $provider !== '') {
                    $attributions[] = [
                        'name' => $provider,
                        'url' => $this->webUrl(data_get($attribution, 'providerUri')),
                    ];
                }
            }

            $results[] = [
                'id' => $id,
                'name' => $name,
                'address' => data_get($place, 'formattedAddress'),
                'maps_url' => $this->webUrl(data_get($place, 'googleMapsUri')),
                'website_url' => $this->webUrl(data_get($place, 'websiteUri')),
                'attributions' => $attributions,
            ];
        }

        return $results;
    }

    private function webUrl(mixed $url): ?string
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);

        return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ! isset($parts['user']) && ! isset($parts['pass']) ? $url : null;
    }
}
