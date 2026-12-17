<?php

declare(strict_types=1);

namespace App\Domain\Trip\Resources;

use App\Domain\Trip\Models\DeliveryStore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DeliveryStore */
class MobileDeliveryStoreResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'store_number' => $this->store_number,
            'name' => $this->name,
            'address' => $this->address,
            'status' => $this->status,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'has_photo' => $this->photo_path !== null,
        ];
    }
}
