<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Repositories\PricingZoneRepository;
use Illuminate\Support\Collection;

class ZoneResolver
{
    public function __construct(private readonly PricingZoneRepository $zones) {}

    public function resolve(?string $zoneId, int $km, bool $pinned = false, ?string $truckCategoryId = null): ?PricingZone
    {
        if ($pinned && $zoneId !== null && $zoneId !== '') {
            $chosen = $this->zones->query()->active()->whereKey($zoneId)
                ->where(fn ($query) => $query->whereNull('truck_category_id')->orWhere('truck_category_id', $truckCategoryId))
                ->first();
            if ($chosen !== null) {
                return $chosen;
            }
        }

        $covering = $this->covering($km, $truckCategoryId);

        return $covering->firstWhere('id', $zoneId) ?? $covering->first();
    }

    /** @return Collection<int, PricingZone> */
    public function covering(int $km, ?string $truckCategoryId): Collection
    {
        return $this->zones->covering($km, $truckCategoryId);
    }
}
