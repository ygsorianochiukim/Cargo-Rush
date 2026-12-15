<?php

declare(strict_types=1);

namespace App\Domain\Trip\Services;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TripAnalyzer
{
    private const ENDPOINTS = [
        'openai' => 'https://api.openai.com/v1/chat/completions',
        'deepseek' => 'https://api.deepseek.com/chat/completions',
    ];

    public function __construct(private readonly RoadDistance $roads, private readonly TripFuelProjection $fuel) {}

    public function analyze(array $draft): array
    {
        $history = $this->routeDistances($draft);
        $planned = isset($draft['distance_km']) ? (float) $draft['distance_km'] : null;
        $source = $history->isNotEmpty() ? 'route_history' : ($planned === null ? null : 'planned');
        $distance = $history->median() ?? $planned;
        if ($distance === null && count($draft['store_ids'] ?? []) <= 1 &&
            isset($draft['origin_lat'], $draft['origin_lng'], $draft['destination_lat'], $draft['destination_lng'])) {
            $route = $this->roads->between(
                (float) $draft['origin_lat'], (float) $draft['origin_lng'],
                (float) $draft['destination_lat'], (float) $draft['destination_lng'],
            );

            if ($route['metres'] > 0) {
                $distance = round($route['metres'] / 1000, 3);
                $source = $route['source'] === 'road' ? 'road' : 'route_estimate';
            }
        }
        $start = isset($draft['pre_trip_odometer_km']) ? (int) $draft['pre_trip_odometer_km'] : null;
        $projection = [
            'distance_km' => $distance,
            'projected_end_odometer_km' => $distance === null || $start === null ? null : (int) round($start + $distance),
            'distance_source' => $source,
            'sample_count' => $history->count(),
            'fuel_projection' => $this->fuel->estimate($draft, $planned ?? $distance),
        ];

        if (! ($draft['include_ai'] ?? true)) {
            return [...$projection, 'analysis' => null, 'analysis_notice' => null];
        }

        return [
            ...$projection,
            ...$this->explain([
                ...$projection,
                'trip_type' => $draft['trip_type'],
                'delivery_stop_count' => count($draft['store_ids'] ?? []),
                'planned_distance_km' => $planned,
                'pre_trip_odometer_km' => $start,
                'historical_minimum_km' => $history->min(),
                'historical_maximum_km' => $history->max(),
            ]),
        ];
    }

    /** @return Collection<int, int> */
    private function routeDistances(array $draft): Collection
    {
        if (blank($draft['origin'] ?? null) || blank($draft['destination'] ?? null)) {
            return collect();
        }

        $stops = $draft['store_ids'] ?? [];
        $origin = $draft['trip_type'] === 'normal' ? $draft['origin'] : mb_strtoupper($draft['origin']);
        $destination = $draft['trip_type'] === 'normal' ? $draft['destination'] : mb_strtoupper($draft['destination']);
        $query = Trip::query()
            ->where('status', StatusValue::Delivered->value)
            ->where('trip_type', $draft['trip_type'])
            ->where('origin', $origin)
            ->where('destination', $destination)
            ->whereColumn('end_odometer_km', '>', DB::raw('COALESCE(start_odometer_km, pre_trip_odometer_km)'));

        $query->where(function (Builder $routes) use ($stops): void {
            $routes->whereJsonLength('delivery_stops', count($stops));
            if ($stops === []) {
                $routes->orWhereNull('delivery_stops');
            }
        });

        foreach ($stops as $index => $id) {
            $query->where("delivery_stops->[{$index}]->store_id", $id);
        }

        return $query->latest('scheduled_at')->orderByDesc('id')->limit(20)
            ->get(['start_odometer_km', 'pre_trip_odometer_km', 'end_odometer_km'])
            ->map(static fn (Trip $trip): int => $trip->end_odometer_km - ($trip->start_odometer_km ?? $trip->pre_trip_odometer_km));
    }

    /** @return array{analysis: ?string, analysis_notice: ?string} */
    private function explain(array $input): array
    {
        $settings = AssistantSetting::query()->first();
        $endpoint = self::ENDPOINTS[$settings?->llm_provider ?? ''] ?? null;
        $key = $settings?->readableCredential('llm_api_key');

        if ($settings === null || $endpoint === null || blank($key)) {
            return ['analysis' => null, 'analysis_notice' => 'Save an AI provider and API key in Assistant Settings to get an AI analysis.'];
        }

        $unavailable = ['analysis' => null, 'analysis_notice' => 'AI analysis is unavailable. Check the provider, key, and model in Assistant Settings or try again.'];

        try {
            $response = Http::withToken($key)->acceptJson()->connectTimeout(5)->timeout(20)->post($endpoint, [
                'model' => $settings->modelName(),
                ($settings->llm_provider === 'openai' ? 'max_completion_tokens' : 'max_tokens') => 500,
                ...($settings->llm_provider === 'deepseek' ? ['thinking' => ['type' => 'disabled']] : []),
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => 'Explain this trucking odometer and fuel projection in two or three concise sentences. Return a JSON object with an analysis string. Use only the supplied values, and never invent values for missing inputs. Fuel efficiency is in km per litre, and fuel money values are in Philippine centavos. A planning_assumption is an example rate, not a measured historical rate. The fuel estimate prefers the explicitly planned distance when provided. Point out the most relevant uncertainty. Route history is the median of recent positive ending-minus-starting readings for trips with the same route and stop order. A starting reading in the history may be manually entered.'],
                    ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR)],
                ],
            ]);
        } catch (ConnectionException) {
            return $unavailable;
        }

        $content = $response->json('choices.0.message.content');
        $analysis = is_string($content) ? (json_decode($content, true)['analysis'] ?? null) : null;

        return $response->successful() && is_string($analysis) && filled($analysis)
            ? ['analysis' => mb_substr(trim($analysis), 0, 1500), 'analysis_notice' => null]
            : $unavailable;
    }
}
