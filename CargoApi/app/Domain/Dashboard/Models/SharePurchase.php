<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class SharePurchase extends Model
{
    use BelongsToCompany, HasUlids;

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'buyer_id', 'buyer_name', 'company_name', 'request_key', 'shares', 'unit_price_cents',
        'status', 'payment_reference', 'decided_by', 'decided_at',
    ];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['shares' => 'integer', 'unit_price_cents' => 'integer', 'decided_at' => 'datetime'];
    }
}
