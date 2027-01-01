<?php

declare(strict_types=1);

namespace App\Domain\Trip\Resources;

use App\Domain\Shared\Http\Resources\ApiResource;
use App\Domain\Trip\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** @mixin Trip */
class AssignedTripResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'assignment_role' => $this->assignment_role ?? ($this->driver_id === $request->user()->driver->id ? 'driver' : 'helper'),
            'status' => $this->status->value,
            'scheduled_at' => $this->iso($this->scheduled_at),
            'delivered_at' => $this->whenHas('delivered_at', fn ($date) => $this->iso($date)),
            'eta' => $this->iso($this->eta),
            'origin' => $this->origin,
            'destination' => $this->destination,
            'pickup_place' => $this->pickup_place,
            'dropoff_place' => $this->dropoff_place,
            'warehouse_name' => $this->warehouse_name,
            'store_description' => $this->store_description,
            'delivery_stops' => array_map(
                static fn (array $stop): array => Arr::only($stop, ['name', 'store_number', 'address']),
                $this->delivery_stops ?? [],
            ),
            'customer' => $this->customer?->name,
            'driver_name' => $this->driver?->name ?? $this->truckerDriver?->name,
            'vehicle_plate' => $this->vehicle?->plate ?? $this->truckerVehicle?->plate,
            'helper_names' => $this->helpers->pluck('name')->all(),
            'cargo' => $this->cargo,
            'pieces' => $this->pieces,
            'weight_kg' => $this->weight_kg,
            'handling' => $this->handling,
        ];
    }
}
