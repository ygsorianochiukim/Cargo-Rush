<?php

declare(strict_types=1);

namespace App\Domain\Trip\Services;

use App\Domain\Shared\Support\Geo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RoadDistance
{
    /** @return array{metres: int, source: 'road'|'estimate'} */
    public function between(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $road = $this->fromService($fromLat, $fromLng, $toLat, $toLng);

        if ($road !== null) {
            return ['metres' => $road, 'source' => 'road'];
        }

        return $this->estimate($fromLat, $fromLng, $toLat, $toLng);
    }

    /** @return array{metres: int, source: 'road'|'estimate', path: list<array{lat: float, lng: float}>} */
    public function route(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $key = (string) config('cargo.routing.ors_key', '');
        if ($key !== '') {
            $cacheKey = $this->cacheKey($fromLat, $fromLng, $toLat, $toLng);
            $routeKey = $cacheKey.':path';
            $cached = Cache::get($routeKey);
            if (is_array($cached)) {
                return $cached;
            }

            $result = $this->ask($key, [[$fromLng, $fromLat], [$toLng, $toLat]], shape: true);
            if ($result !== null) {
                $route = ['metres' => $result['metres'], 'source' => 'road', 'path' => $result['path']];
                $expires = now()->addDays((int) config('cargo.routing.cache_days', 90));
                Cache::put($cacheKey, $result['metres'], $expires);
                Cache::put($routeKey, $route, $expires);

                return $route;
            }

            $metres = Cache::get($cacheKey);
            if (is_int($metres)) {
                return ['metres' => $metres, 'source' => 'road', 'path' => []];
            }
        }

        return [...$this->estimate($fromLat, $fromLng, $toLat, $toLng), 'path' => []];
    }

    /**
     * @param  list<array{lat: float, lng: float}>  $stops
     * @return array{metres: int, path: list<array{lat: float, lng: float}>}|null
     */
    public function orderedRoadRoute(array $stops): ?array
    {
        $key = (string) config('cargo.routing.ors_key', '');
        if ($key === '') {
            return null;
        }

        $coordinates = array_map(static fn (array $stop): array => [$stop['lng'], $stop['lat']], $stops);
        $cacheKey = 'ordered-road-route:'.config('cargo.routing.profile').':'.hash('sha256', json_encode($coordinates, JSON_THROW_ON_ERROR));

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $route = $this->ask($key, $coordinates, shape: true);
        if ($route === null || $route['metres'] <= 0) {
            return null;
        }

        Cache::put($cacheKey, $route, now()->addDays((int) config('cargo.routing.cache_days', 90)));

        return $route;
    }

    /** @return array{metres: int, source: 'estimate'} */
    private function estimate(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $straight = Geo::metresBetween($fromLat, $fromLng, $toLat, $toLng);

        return [
            'metres' => (int) round($straight * (float) config('cargo.routing.detour_factor', 1.4)),
            'source' => 'estimate',
        ];
    }

    private function fromService(float $fromLat, float $fromLng, float $toLat, float $toLng): ?int
    {
        $key = (string) config('cargo.routing.ors_key', '');

        if ($key === '') {
            return null;
        }

        $cacheKey = $this->cacheKey($fromLat, $fromLng, $toLat, $toLng);

        $cached = Cache::get($cacheKey);

        if (is_int($cached)) {
            return $cached;
        }

        $metres = $this->ask($key, [[$fromLng, $fromLat], [$toLng, $toLat]])['metres'] ?? null;

        if ($metres !== null) {
            Cache::put($cacheKey, $metres, now()->addDays((int) config('cargo.routing.cache_days', 90)));
        }

        return $metres;
    }

    private function cacheKey(float ...$coordinates): string
    {
        return 'road-distance:'.implode(',', array_map(
            static fn (float $v): string => number_format($v, 4, '.', ''),
            $coordinates,
        ));
    }

    /**
     * @param  list<array{float, float}>  $coordinates  Longitude and latitude pairs in route order.
     * @return array{metres: int, path: list<array{lat: float, lng: float}>}|null
     */
    private function ask(string $key, array $coordinates, bool $shape = false): ?array
    {
        $url = rtrim((string) config('cargo.routing.ors_url'), '/')
            .'/v2/directions/'.config('cargo.routing.profile', 'driving-hgv').($shape ? '/geojson' : '');

        try {
            $response = Http::withHeaders(['Authorization' => $key])
                ->acceptJson()
                ->timeout((int) config('cargo.routing.timeout', 6))
                ->post($url, [
                    'coordinates' => $coordinates,
                    ...($shape ? ['instructions' => false] : []),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Road distance: routing service unreachable', ['error' => $e->getMessage()]);

            return null;
        }

        $metres = $response->successful()
            ? $response->json($shape ? 'features.0.properties.summary.distance' : 'routes.0.summary.distance')
            : null;

        if (! is_numeric($metres)) {
            Log::warning('Road distance: no route', [
                'status' => $response->status(),
                'error' => $response->json('error.message') ?? $response->json('error'),
            ]);

            return null;
        }

        $path = [];
        if ($shape && $response->json('features.0.geometry.type') === 'LineString') {
            foreach ((array) $response->json('features.0.geometry.coordinates') as $coordinate) {
                if (is_array($coordinate) && is_numeric($coordinate[0] ?? null) && is_numeric($coordinate[1] ?? null)) {
                    $path[] = ['lat' => (float) $coordinate[1], 'lng' => (float) $coordinate[0]];
                }
            }
        }

        return ['metres' => (int) round((float) $metres), 'path' => $path];
    }
}
