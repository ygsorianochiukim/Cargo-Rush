<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class FreightRate extends Model
{
    use BelongsToCompany, HasUlids;

    public const BULK_WEIGHT_MILLI = 1_000_000;

    protected $fillable = [
        'service', 'origin', 'destination', 'included_milli', 'base_cents', 'excess_cents', 'bulk_excess_cents', 'lead_time', 'listed',
    ];

    protected function casts(): array
    {
        return [
            'service' => FreightService::class,
            'included_milli' => 'integer',
            'base_cents' => 'integer',
            'excess_cents' => 'integer',
            'bulk_excess_cents' => 'integer',
            'listed' => 'boolean',
        ];
    }

    public function excessPriceAt(int $quantityMilli): int
    {
        if ($this->service === FreightService::AirGeneral && $quantityMilli >= self::BULK_WEIGHT_MILLI && $this->bulk_excess_cents !== null) {
            return $this->bulk_excess_cents;
        }

        return (int) $this->excess_cents;
    }
}
