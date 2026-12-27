<?php

declare(strict_types=1);

namespace App\Domain\Vehicle\Resources;

use App\Domain\Shared\Http\Resources\ApiResource;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Http\Request;

/** @mixin Vehicle */
class VehicleResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['size:id,cbm', 'truckCategory:id,name']);

        return [
            'id' => $this->id,
            'plate' => $this->plate,
            'model' => $this->model,
            'registration_no' => $this->registration_no,
            'capacity_kg' => $this->capacity_kg,
            'status' => $this->status->value,
            'driver_id' => $this->driver_id,
            'driver_name' => $this->driver?->name,
            'odometer_km' => $this->odometer_km,
            'next_service_km' => $this->next_service_km,
            'km_to_service' => $this->kmToService(),

            'arrangement' => $this->terms()->value,
            'arrangement_label' => $this->terms()->label(),
            'hired' => $this->terms()->isHired(),
            'wheels' => $this->wheels,
            'truck_category_id' => $this->truck_category_id,
            'truck_category_name' => $this->truckCategory?->name,
            'chiller_profile' => $this->chiller_profile,
            'chiller_size_cbm' => $this->chillerSize?->cbm,
            'truck_size_id' => $this->truck_size_id,
            'truck_size_cbm' => $this->size?->cbm,

            'owner_name' => $this->owner_name,
            'owner_contact' => $this->owner_contact,
            'rent_cents' => $this->rent_cents,
            'rent_due_day' => $this->rent_due_day,

            'share_bp' => $this->terms()->sharesRevenue() ? $this->shareRateBp() : null,
            'shares_revenue' => $this->sharesRevenue(),
            'owner_trucker_id' => $this->owner_trucker_id,
            'owner_trucker_name' => $this->whenLoaded(
                'ownerPartner',
                fn () => $this->ownerPartner?->name,
            ),

            ...$this->stamps(),
        ];
    }
}
