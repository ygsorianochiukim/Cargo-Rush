<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Resources;

use App\Domain\Shared\Http\Resources\ApiResource;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Http\Request;

/** @mixin Trucker */
class TruckerResource extends ApiResource
{
    public function __construct($resource, private readonly ?string $defaultPassword = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'business_name' => $this->business_name,
            'phone' => $this->phone,
            ...($this->relationLoaded('user') && $request->user()?->hasPermission('truckers.manage') ? [
                'login_username' => $this->user?->username,
            ] : []),
            ...($this->defaultPassword === null ? [] : ['default_password' => $this->defaultPassword]),
            ...($request->routeIs('truckers.owners.*') ? [
                'trip_ticket_email' => $this->trip_ticket_email,
                'trip_ticket_cc_email' => $this->trip_ticket_cc_email,
                'billing_email' => $this->billing_email,
                'billing_cc_email' => $this->billing_cc_email,
            ] : []),
            'licence_no' => $this->licence_no,
            'licence_expiry' => $this->licence_expiry?->toDateString(),

            'status' => $this->status->value,
            'is_online' => $this->is_online,
            'can_take_work' => $this->canTakeWork(),

            'commission_bp' => $this->commissionRateBp(),

            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'located_at' => $this->iso($this->located_at),
            'position_fresh' => $this->hasFreshPosition(),

            'trips_completed' => $this->trips_completed,
            'user_id' => $this->user_id,

            'vehicles' => TruckerVehicleResource::collection($this->whenLoaded('vehicles')),
            'drivers' => TruckerDriverResource::collection($this->whenLoaded('drivers')),

            ...$this->stamps(),
        ];
    }
}
