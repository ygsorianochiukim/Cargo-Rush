<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Repositories;

use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Repositories\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class PricingZoneRepository extends Repository
{
    protected function model(): string
    {
        return PricingZone::class;
    }

    public function query(): Builder
    {
        return PricingZone::query()
            ->with(['brackets.truckCategory', 'truckCategory:id,key'])
            ->inBandOrder();
    }

    protected function searchable(): array
    {
        return ['name', 'code', 'notes'];
    }

    /** @return Collection<int, PricingZone> */
    public function active(): Collection
    {
        return $this->query()->where('status', StatusValue::Active->value)->get();
    }

    /** @return Collection<int, PricingZone> */
    public function covering(int $km, ?string $truckCategoryId): Collection
    {
        $zones = $this->query()->active();
        $hasClassZones = $truckCategoryId !== null
            && (clone $zones)->where('truck_category_id', $truckCategoryId)->exists();
        if ($hasClassZones) {
            return $zones->where('truck_category_id', $truckCategoryId)->covering($km)->get();
        }

        $general = (clone $zones)->whereNull('truck_category_id');
        if ($general->exists()) {
            return $general->covering($km)->get();
        }

        return $this->dryGoodsFallback($zones, $truckCategoryId)->covering($km)->get();
    }

    public function compatible(?string $truckCategoryId): Builder
    {
        return PricingZone::query()->where(function (Builder $zones) use ($truckCategoryId): void {
            $zones->whereNull('truck_category_id')->orWhere('truck_category_id', $truckCategoryId)
                ->orWhere(fn (Builder $fallback) => $this->dryGoodsFallback($fallback, $truckCategoryId));
        });
    }

    private function dryGoodsFallback(Builder $zones, ?string $truckCategoryId): Builder
    {
        return $zones->whereRelation('truckCategory', 'key', 'dry-goods')
            ->when($truckCategoryId !== null, fn (Builder $query) => $query->whereHas(
                'brackets', fn (Builder $lines) => $lines->where('truck_category_id', $truckCategoryId),
            ));
    }

    public function findByCode(string $code): ?PricingZone
    {
        return $this->query()->where('code', $code)->first();
    }
}
