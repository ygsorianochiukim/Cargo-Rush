<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use Illuminate\Database\Eloquent\Model;

class PublishedRateBook extends Model
{
    public const ROAD2GO_2026 = 'road2go-2026';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['rates' => 'array'];
    }
}
