<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\TruckerVehicle;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TruckSize extends Model
{
    use BelongsToCompany, HasUlids, SoftDeletes;

    protected $fillable = [
        'key', 'name', 'cbm', 'status', 'quotation_pricing_mode', 'quotation_per_km_cents',
        'quotation_distance_tier', 'quotation_weight_tier',
    ];

    protected function casts(): array
    {
        return [
            'cbm' => 'integer',
            'quotation_per_km_cents' => 'integer',
            'quotation_distance_tier' => 'array',
            'quotation_weight_tier' => 'array',
            'status' => StatusValue::class,
        ];
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function truckerVehicles(): HasMany
    {
        return $this->hasMany(TruckerVehicle::class);
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function brackets(): HasMany
    {
        return $this->hasMany(PricingBracket::class);
    }

    public function isActive(): bool
    {
        return $this->status === StatusValue::Active;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', StatusValue::Active->value);
    }

    public function scopeSmallestFirst(Builder $query): Builder
    {
        return $query->orderBy('cbm')->orderBy('name');
    }

    public function scopeHasQuotationRates(Builder $query): Builder
    {
        return $query->where(fn (Builder $rates) => $rates
            ->where(fn (Builder $distance) => $distance->whereNotNull('quotation_per_km_cents')
                ->where(fn (Builder $mode) => $mode->where('quotation_pricing_mode', 'distance')->orWhereNull('quotation_pricing_mode')))
            ->orWhere(fn (Builder $weight) => $weight->whereNotNull('quotation_weight_tier')
                ->where(fn (Builder $mode) => $mode->where('quotation_pricing_mode', 'weight')->orWhereNull('quotation_pricing_mode')))
            ->orWhere(fn (Builder $combined) => $combined->where('quotation_pricing_mode', 'combined')
                ->whereNotNull('quotation_per_km_cents')->whereNotNull('quotation_distance_tier')->whereNotNull('quotation_weight_tier')));
    }

    public function quotationPricingMode(): string
    {
        return $this->quotation_pricing_mode ?? match (true) {
            $this->quotation_weight_tier !== null => 'weight',
            $this->quotation_per_km_cents !== null => 'distance',
            default => 'hidden',
        };
    }

    public static function sizedForWheels(?int $wheels): ?self
    {
        if ($wheels === null) {
            return null;
        }

        return self::query()
            ->active()
            ->smallestFirst()
            ->get()
            ->first(fn (self $size): bool => $size->wheels() === $wheels);
    }

    public function wheels(): ?int
    {
        if (preg_match('/^(\d+)-wheeler$/', (string) $this->key, $m) === 1
            || preg_match('/^\s*(\d+)\s*-?\s*wheel/i', (string) $this->name, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    public function sizeUnsizedVehicles(): int
    {
        $wheels = $this->wheels();

        if ($wheels === null || ! $this->isActive()) {
            return 0;
        }

        return Vehicle::query()
            ->where('wheels', $wheels)
            ->whereNull('truck_size_id')
            ->update(['truck_size_id' => $this->id]);
    }
}
