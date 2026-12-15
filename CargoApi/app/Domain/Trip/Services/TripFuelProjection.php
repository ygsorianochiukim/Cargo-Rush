<?php

declare(strict_types=1);

namespace App\Domain\Trip\Services;

use App\Domain\Pricing\Services\FuelIndex;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TripFuelProjection
{
    public function __construct(private readonly FuelIndex $prices) {}

    public static function inputRules(): array
    {
        return [
            'projected_fuel_price_cents' => ['sometimes', 'nullable', 'integer', 'between:1,100000'],
            'projected_km_per_litre' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'between:0.1,100'],
        ];
    }

    public static function calculate(float $distance, ?float $efficiency, ?int $price): array
    {
        $litres = $distance > 0 && $efficiency > 0 ? $distance / $efficiency : null;

        return [
            'distance_km' => $distance > 0 ? $distance : null,
            'km_per_litre' => $efficiency,
            'price_per_litre_cents' => $price,
            'litres' => $litres === null ? null : round($litres, 2),
            'cost_cents' => $litres === null || $price === null ? null : (int) round($litres * $price),
        ];
    }

    public function estimate(array $draft, ?float $distance): array
    {
        $price = isset($draft['projected_fuel_price_cents']) ? (int) $draft['projected_fuel_price_cents'] : null;
        $priceSource = $price === null ? null : 'entered';
        if ($price === null) {
            $price = $this->prices->currentPriceCents();
            $priceSource = $price === null ? null : 'diesel_index';
        }

        $efficiency = isset($draft['projected_km_per_litre']) ? (float) $draft['projected_km_per_litre'] : null;
        $vehicle = isset($draft['vehicle_id']) ? Vehicle::query()->with('size')->find($draft['vehicle_id']) : null;
        $size = $vehicle?->size;
        $efficiencySource = $efficiency === null ? null : 'entered';
        $samples = 0;

        if ($efficiency === null && $vehicle !== null) {
            $history = $this->efficiencies('vehicle_id', $vehicle->id);
            $efficiencySource = 'vehicle_history';
            if ($history->isEmpty() && $size !== null) {
                $history = $this->efficiencies('truck_size_id', $size->id);
                $efficiencySource = 'truck_size_history';
            }

            $samples = $history->count();
            $efficiency = $samples > 0 ? round($history->median(), 2) : null;
            if ($efficiency === null) {
                $efficiency = $size?->cbm === 28 ? 4.0 : null;
                $efficiencySource = $efficiency === null ? null : 'planning_assumption';
            }
        }

        return [
            ...self::calculate($distance ?? 0, $efficiency, $price),
            'price_source' => $priceSource,
            'efficiency_source' => $efficiencySource,
            'sample_count' => $samples,
            'truck_size_cbm' => $size?->cbm,
        ];
    }

    /** @return Collection<int, float> */
    private function efficiencies(string $column, string $id): Collection
    {
        return Trip::query()
            ->where($column, $id)
            ->where('status', StatusValue::Delivered->value)
            ->whereColumn('end_odometer_km', '>', DB::raw('COALESCE(start_odometer_km, pre_trip_odometer_km)'))
            ->withWhereHas('deliveryLog', fn ($logs) => $logs
                ->where('status', StatusValue::Delivered->value)->where('fuel_litres', '>', 0))
            ->latest('scheduled_at')->orderByDesc('id')->limit(20)
            ->get(['id', 'start_odometer_km', 'pre_trip_odometer_km', 'end_odometer_km'])
            ->map(static fn (Trip $trip): float => ($trip->end_odometer_km - ($trip->start_odometer_km ?? $trip->pre_trip_odometer_km)) / $trip->deliveryLog->fuel_litres)
            ->filter(static fn (float $rate): bool => $rate >= 0.1 && $rate <= 100);
    }
}
