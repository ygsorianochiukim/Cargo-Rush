<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerRateCard extends Model
{
    use HasUlids;

    protected $fillable = ['name'];

    public function rates(): HasMany
    {
        return $this->hasMany(CustomerRate::class, 'rate_card_id');
    }
}
