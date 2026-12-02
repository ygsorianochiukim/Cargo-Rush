<?php

declare(strict_types=1);

namespace App\Domain\Trip\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class TripCategoryOption extends Model
{
    use BelongsToCompany, HasUlids;

    public const DEFAULTS = ['Dry goods', 'Stock transfer'];

    protected $fillable = ['name', 'normalized_name', 'archived'];

    protected function casts(): array
    {
        return ['archived' => 'boolean'];
    }
}
