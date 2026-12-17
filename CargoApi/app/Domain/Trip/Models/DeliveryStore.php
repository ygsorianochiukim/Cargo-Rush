<?php

declare(strict_types=1);

namespace App\Domain\Trip\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class DeliveryStore extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['name', 'store_number', 'address', 'contact', 'status', 'latitude', 'longitude'];

    protected $hidden = ['company_id', 'photo_path'];

    protected $attributes = [
        'status' => 'active',
        'name' => null,
        'store_number' => null,
        'address' => null,
        'latitude' => null,
        'longitude' => null,
    ];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }
}
