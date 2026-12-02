<?php

declare(strict_types=1);

namespace App\Domain\Trip\DTO;

use App\Domain\Shared\DTO\Data;
use App\Domain\Shared\Enums\StatusValue;

final class TripData extends Data
{
    public function __construct(
        public readonly ?string $customer_id = null,
        public readonly ?string $origin = null,
        public readonly ?float $origin_lat = null,
        public readonly ?float $origin_lng = null,
        public readonly ?string $destination = null,
        public readonly ?float $destination_lat = null,
        public readonly ?float $destination_lng = null,
        public readonly ?string $cargo = null,
        public readonly ?int $weight_kg = null,
        public readonly ?int $pieces = null,
        public readonly ?string $handling = null,
        public readonly ?int $price_cents = null,
        public readonly ?int $driver_allowance_cents = null,
        public readonly ?int $helper_allowance_cents = null,
        public readonly ?int $toll_cents = null,
        public readonly ?string $currency = null,
        public readonly ?string $driver_id = null,
        /** @var string[]|null */
        public readonly ?array $helper_ids = null,
        public readonly ?string $vehicle_id = null,
        public readonly ?string $truck_category_id = null,
        public readonly ?string $truck_size_id = null,
        public readonly ?string $pricing_zone_id = null,
        public readonly ?StatusValue $status = null,
        public readonly ?string $pickup_place = null,
        public readonly ?string $dropoff_place = null,
        public readonly ?string $scheduled_at = null,
        public readonly ?string $eta = null,
        public readonly ?int $distance_total_m = null,
        public readonly ?int $requested_by = null,
        public readonly ?string $trip_type = null,
        public readonly ?array $delivery_stops = null,
        public readonly ?int $driver_salary_cents = null,
        public readonly ?int $helper_salary_cents = null,
        public readonly ?int $allowance_cents = null,
        public readonly ?string $store_description = null,
        public readonly ?string $warehouse_name = null,
        public readonly ?array $trip_categories = null,
    ) {}

    protected static function hydrate(array $attributes): static
    {
        return new self(
            customer_id: $attributes['customer_id'] ?? null,
            origin: $attributes['origin'] ?? null,
            origin_lat: isset($attributes['origin_lat']) ? (float) $attributes['origin_lat'] : null,
            origin_lng: isset($attributes['origin_lng']) ? (float) $attributes['origin_lng'] : null,
            destination: $attributes['destination'] ?? null,
            destination_lat: isset($attributes['destination_lat']) ? (float) $attributes['destination_lat'] : null,
            destination_lng: isset($attributes['destination_lng']) ? (float) $attributes['destination_lng'] : null,
            cargo: $attributes['cargo'] ?? null,
            weight_kg: isset($attributes['weight_kg']) ? (int) $attributes['weight_kg'] : null,
            pieces: isset($attributes['pieces']) ? (int) $attributes['pieces'] : null,
            handling: $attributes['handling'] ?? null,
            price_cents: isset($attributes['price_cents']) ? (int) $attributes['price_cents'] : null,
            driver_allowance_cents: isset($attributes['driver_allowance_cents']) ? (int) $attributes['driver_allowance_cents'] : null,
            helper_allowance_cents: isset($attributes['helper_allowance_cents']) ? (int) $attributes['helper_allowance_cents'] : null,
            driver_salary_cents: isset($attributes['driver_salary_cents']) ? (int) $attributes['driver_salary_cents'] : null,
            helper_salary_cents: isset($attributes['helper_salary_cents']) ? (int) $attributes['helper_salary_cents'] : null,
            allowance_cents: isset($attributes['allowance_cents']) ? (int) $attributes['allowance_cents'] : null,
            toll_cents: isset($attributes['toll_cents']) ? (int) $attributes['toll_cents'] : null,
            currency: $attributes['currency'] ?? null,
            driver_id: $attributes['driver_id'] ?? null,
            helper_ids: isset($attributes['helper_ids']) ? array_values(array_map('strval', (array) $attributes['helper_ids'])) : null,
            vehicle_id: $attributes['vehicle_id'] ?? null,
            truck_category_id: $attributes['truck_category_id'] ?? null,
            truck_size_id: $attributes['truck_size_id'] ?? null,
            pricing_zone_id: $attributes['pricing_zone_id'] ?? null,
            status: isset($attributes['status']) ? StatusValue::from($attributes['status']) : null,
            pickup_place: $attributes['pickup_place'] ?? null,
            dropoff_place: $attributes['dropoff_place'] ?? null,
            scheduled_at: $attributes['scheduled_at'] ?? null,
            eta: $attributes['eta'] ?? null,
            distance_total_m: isset($attributes['distance_total_m']) ? (int) $attributes['distance_total_m'] : null,
            requested_by: isset($attributes['requested_by']) ? (int) $attributes['requested_by'] : null,
            trip_type: $attributes['trip_type'] ?? null,
            delivery_stops: $attributes['delivery_stops'] ?? null,
            store_description: $attributes['store_description'] ?? null,
            warehouse_name: $attributes['warehouse_name'] ?? null,
            trip_categories: $attributes['trip_categories'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'customer_id' => $this->customer_id,
            'origin' => $this->origin,
            'origin_lat' => $this->origin_lat,
            'origin_lng' => $this->origin_lng,
            'destination' => $this->destination,
            'destination_lat' => $this->destination_lat,
            'destination_lng' => $this->destination_lng,
            'cargo' => $this->cargo,
            'weight_kg' => $this->weight_kg,
            'pieces' => $this->pieces,
            'handling' => $this->handling,
            'price_cents' => $this->price_cents,
            'driver_allowance_cents' => $this->driver_allowance_cents,
            'helper_allowance_cents' => $this->helper_allowance_cents,
            'driver_salary_cents' => $this->driver_salary_cents,
            'helper_salary_cents' => $this->helper_salary_cents,
            'allowance_cents' => $this->allowance_cents,
            'toll_cents' => $this->toll_cents,
            'currency' => $this->currency,
            'driver_id' => $this->driver_id,
            'vehicle_id' => $this->vehicle_id,
            'truck_category_id' => $this->truck_category_id,
            'truck_size_id' => $this->truck_size_id,
            'pricing_zone_id' => $this->pricing_zone_id,
            'status' => $this->status?->value,
            'pickup_place' => $this->pickup_place,
            'dropoff_place' => $this->dropoff_place,
            'scheduled_at' => $this->scheduled_at,
            'eta' => $this->eta,
            'distance_total_m' => $this->distance_total_m,
            'requested_by' => $this->requested_by,
            'trip_type' => $this->trip_type,
            'delivery_stops' => $this->delivery_stops,
            'store_description' => $this->store_description,
            'warehouse_name' => $this->warehouse_name,
            'trip_categories' => $this->trip_categories,
        ];
    }
}
