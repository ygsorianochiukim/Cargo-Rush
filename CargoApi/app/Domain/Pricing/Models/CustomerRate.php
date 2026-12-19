<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Customer\Models\Customer;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerRate extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['label', 'amount_cents', 'notes'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'zone_rate' => 'array', 'route_fuel' => 'array', 'is_draft' => 'boolean'];
    }

    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('is_draft', false);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sourceBracket(): BelongsTo
    {
        return $this->belongsTo(PricingBracket::class, 'source_bracket_id');
    }

    /** @return array{driver_salary_cents: ?int, helper_salary_cents: ?int, allowance_cents: ?int} */
    public function cardCrewRates(): array
    {
        $crew = $this->zone_rate['bracket'] ?? $this->route_fuel['crew_rates'] ?? [];
        $source = $this->source_bracket_id === null || $this->isTransferredBand() ? null : $this->sourceBracket;

        return [
            'driver_salary_cents' => $crew['driver_salary_cents'] ?? $source?->driver_salary_cents,
            'helper_salary_cents' => $crew['helper_salary_cents'] ?? $source?->helper_salary_cents,
            'allowance_cents' => $crew['allowance_cents'] ?? $source?->allowance_cents,
        ];
    }

    public function isTransferredBand(): bool
    {
        return $this->zone_rate['transferred'] ?? false;
    }
}
