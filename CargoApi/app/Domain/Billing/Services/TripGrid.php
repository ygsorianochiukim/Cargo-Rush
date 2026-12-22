<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Trip\Models\DeliveryStore;
use App\Domain\Trip\Models\Trip;
use Illuminate\Support\Collection;

final class TripGrid
{
    public function __construct(private readonly PricingService $pricing) {}

    public function storeNumbers(Collection $trips): Collection
    {
        $unlabelledStores = $trips->filter(fn (Trip $trip): bool => ($trip->trip_type ?? 'normal') === 'normal')
            ->flatMap(fn (Trip $trip) => $trip->delivery_stops ?? [])
            ->filter(fn (array $stop): bool => ($stop['store_number'] ?? '') === '')
            ->pluck('store_id')->filter()->unique()->values();

        return $unlabelledStores->isEmpty() ? collect() : DeliveryStore::query()
            ->whereKey($unlabelledStores->all())->whereNotNull('store_number')->pluck('store_number', 'id');
    }

    public function row(Trip $trip, ?Collection $storeNumbers = null): array
    {
        $type = match ($trip->trip_type) {
            'stock_transfer' => 'Stock transfer',
            'special' => 'Special trip',
            default => null,
        };
        $cbm = $trip->truckSize?->cbm ?? $trip->truckerVehicle?->size?->cbm ?? $trip->vehicle?->size?->cbm
            ?? ($trip->trip_type === 'stock_transfer' ? 28 : $this->pricing->cardCbm());

        return [
            'plate' => $trip->truckerVehicle?->plate ?? $trip->vehicle?->plate,
            'destination' => match ($trip->trip_type) {
                'stock_transfer' => 'STOCK TRANSFER',
                'special' => mb_strtoupper(implode(' - ', array_filter([$trip->destination, $trip->warehouse_name], filled(...)))),
                default => $trip->destination,
            },
            'store_description' => match ($trip->trip_type) {
                'stock_transfer' => mb_strtoupper(implode(' TO ', array_filter([$trip->origin, $trip->destination], filled(...)))),
                'special' => 'SPECIAL TRIP',
                default => null,
            },
            'drops' => $type === null ? count($trip->delivery_stops ?? []) : 0,
            'stores' => $storeNumbers === null ? [] : array_map(static fn (array $stop): string => ($stop['store_number'] ?? '') !== ''
                ? $stop['store_number']
                : ($storeNumbers->get($stop['store_id'] ?? '') ?? $stop['name']), $type === null ? ($trip->delivery_stops ?? []) : []),
            'zone' => $trip->trip_type === 'stock_transfer' ? null
                : ($trip->pricingZone?->code ?? $trip->customerRate?->zone_rate['band']['code'] ?? null),
            'additional_zone' => $trip->additional_zone_id ? $trip->additionalZone?->code : null,
            'remarks' => $trip->notes,
            'size' => "{$cbm} CBM",
            'reference' => $trip->reference,
            'fuel_paid_by_owner' => (bool) $trip->deliveryLog?->fuel_paid_by_owner,
            'type' => $type,
        ];
    }
}
