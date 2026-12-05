<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpenBusinessDirectory
{
    public function __construct(private readonly MarketingProspecting $contacts) {}

    public function search(string $sector, string $region): array
    {
        $cacheKey = 'marketing-osm-listings:'.hash('sha256', Str::lower($sector).'|'.Str::lower($region));

        try {
            return Cache::remember($cacheKey, now()->addHours(4), function () use ($sector, $region): array {
                $bounds = $this->bounds($region);
                $query = '[out:json][timeout:15][maxsize:16777216];('.$this->filters($sector, $bounds).');out tags 40;';
                try {
                    $response = $this->client()->asForm()->post(config('services.marketing.osm_overpass_url'), ['data' => $query]);
                    if ($response->successful() && is_array($response->json('elements')) && ! $response->json('remark')) {
                        $listings = $this->listings($response->json('elements'));
                        if ($listings !== []) {
                            return $listings;
                        }
                    }
                } catch (ConnectionException) {
                    // The independent directory can still find named listings during an Overpass outage.
                }

                return $this->fallback($sector, $bounds);
            });
        } catch (ConnectionException) {
            abort(502, 'The free business directory is temporarily unavailable.');
        }
    }

    private function fallback(string $sector, string $bounds): array
    {
        [$south, $west, $north, $east] = explode(',', $bounds);
        $response = $this->client()->timeout(8)->get(config('services.marketing.osm_photon_url'), [
            'q' => Str::words($sector, 1, ''),
            'bbox' => "{$west},{$south},{$east},{$north}",
            'limit' => 20,
        ]);
        $features = $response->json('features');
        abort_unless($response->successful() && is_array($features), 502, 'The free business directory is temporarily unavailable.');
        $types = ['N' => 'node', 'W' => 'way', 'R' => 'relation'];
        $elements = [];
        foreach ($features as $feature) {
            $place = data_get($feature, 'properties');
            if (! is_array($place) || ($place['countrycode'] ?? null) !== 'PH'
                || ! in_array($place['osm_key'] ?? null, ['shop', 'office', 'industrial', 'craft', 'amenity', 'building', 'man_made'], true)) {
                continue;
            }
            $elements[] = [
                'type' => $types[$place['osm_type'] ?? ''] ?? null,
                'id' => $place['osm_id'] ?? null,
                'tags' => [
                    'name' => $place['name'] ?? null,
                    'addr:housenumber' => $place['housenumber'] ?? null,
                    'addr:street' => $place['street'] ?? null,
                    'addr:city' => $place['city'] ?? null,
                ],
            ];
        }

        return $this->listings($elements);
    }

    private function bounds(string $region): string
    {
        return Cache::remember('marketing-osm-area:'.hash('sha256', Str::lower($region)), now()->addDays(30), function () use ($region): string {
            abort_unless(Cache::add('marketing-osm-geocoding', true, 1), 429, 'The free directory is busy. Try again in a moment.');
            $response = $this->client()->timeout(8)->get(config('services.marketing.osm_geocoder_url'), [
                'q' => $region,
                'countrycodes' => 'ph',
                'format' => 'jsonv2',
                'limit' => 3,
                'accept-language' => 'en',
            ]);
            abort_unless($response->successful(), 502, 'The free directory could not look up the target area.');
            $bounds = collect($response->json())->first(fn ($place) => in_array(data_get($place, 'category'), ['boundary', 'place'], true));
            $box = data_get($bounds, 'boundingbox');
            if (! is_array($box) || count($box) !== 4 || count(array_filter($box, 'is_numeric')) !== 4) {
                throw ValidationException::withMessages(['region' => 'Use a Philippine city, province, or region for the target area.']);
            }
            [$south, $north, $west, $east] = array_values(array_map('floatval', $box));
            if ($south < -90 || $north > 90 || $west < -180 || $east > 180 || $south >= $north || $west >= $east
                || $north - $south > 5 || $east - $west > 5) {
                throw ValidationException::withMessages(['region' => 'Choose a smaller city, province, or region.']);
            }

            return sprintf('%.6F,%.6F,%.6F,%.6F', $south, $west, $north, $east);
        });
    }

    private function filters(string $sector, string $bounds): string
    {
        $sector = Str::lower(Str::ascii($sector));
        $filters = match (true) {
            (bool) preg_match('/\b(wholesal\w*|distribut\w*)\b/', $sector) => ['["shop"="wholesale"]', '["office"="wholesale"]'],
            (bool) preg_match('/\b(manufactur\w*|factor\w*)\b/', $sector) => ['["industrial"="factory"]', '["man_made"="works"]'],
            (bool) preg_match('/\b(warehous\w*|logistics|freight)\b/', $sector) => ['["building"="warehouse"]', '["office"="logistics"]'],
            (bool) preg_match('/\b(grocer\w*|supermarket\w*)\b/', $sector) => ['["shop"="supermarket"]'],
            (bool) preg_match('/\b(hardware|construction supplies)\b/', $sector) => ['["shop"~"^(hardware|doityourself|trade)$"]'],
            default => [],
        };
        $words = preg_split('/[^a-z0-9]+/', $sector, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_slice(array_values(array_filter($words, fn (string $word) => strlen($word) >= 4
            && ! in_array($word, ['business', 'businesses', 'company', 'companies'], true))), 0, 5);
        if ($words !== []) {
            // Only letters and digits reach the Overpass regex.
            $filters[] = '["name"~"'.implode('|', $words).'",i]["office"]';
            $filters[] = '["name"~"'.implode('|', $words).'",i]["shop"]';
        }
        if ($filters === []) {
            throw ValidationException::withMessages(['sector' => 'Enter a business type such as wholesalers, factories, or warehouses.']);
        }

        return implode('', array_map(fn (string $filter) => "nwr{$filter}[\"name\"]({$bounds});", $filters));
    }

    private function listings(array $elements): array
    {
        $listings = [];
        foreach ($elements as $element) {
            $type = data_get($element, 'type');
            $id = data_get($element, 'id');
            $tags = data_get($element, 'tags');
            $name = Str::limit($this->tag($tags, 'name'), 160, '');
            if (! in_array($type, ['node', 'way', 'relation'], true) || ! is_int($id) || $name === '') {
                continue;
            }
            $website = $this->tag($tags, 'contact:website') ?: $this->tag($tags, 'website');
            $domain = strlen($website) <= 1000 ? $this->contacts->domain($website) : null;
            $emails = explode(';', $this->tag($tags, 'contact:email') ?: $this->tag($tags, 'email'));
            $email = $domain === null ? null : collect($emails)->map(fn (string $value) => Str::lower(trim($value)))
                ->first(fn (string $value) => $this->contacts->isBusinessEmail($value, $domain));
            $key = $domain ?? "{$type}/{$id}";
            if (isset($listings[$key]) && ($listings[$key]['email'] !== null || $email === null)) {
                continue;
            }
            $listings[$key] = [
                'id' => "{$type}/{$id}",
                'name' => $name,
                'source_url' => $domain === null ? null : $website,
                'domain' => $domain,
                'email' => $email,
                'phone' => Str::limit($this->tag($tags, 'contact:phone') ?: $this->tag($tags, 'phone'), 80, ''),
                'address' => Str::limit($this->tag($tags, 'addr:full') ?: implode(', ', array_filter([
                    trim($this->tag($tags, 'addr:housenumber').' '.$this->tag($tags, 'addr:street')),
                    $this->tag($tags, 'addr:city') ?: $this->tag($tags, 'addr:municipality'),
                ])), 250, ''),
                'listing_url' => "https://www.openstreetmap.org/{$type}/{$id}",
            ];
        }

        return array_values($listings);
    }

    private function tag(mixed $tags, string $key): string
    {
        $value = is_array($tags) ? ($tags[$key] ?? '') : '';

        return is_string($value) ? Str::squish($value) : '';
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()->withUserAgent('CargoRushProspecting/1.0 (https://www.cargorush-logistics.com/; cargorush.ssrvices@gmail.com)')
            ->withoutRedirecting()->connectTimeout(4)->timeout(20);
    }
}
