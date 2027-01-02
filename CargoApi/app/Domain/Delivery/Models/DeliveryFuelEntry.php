<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Models;

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryFuelEntry extends Model
{
    use BelongsToCompany, HasUlids;

    public const EXPENSE = 'expense';

    public const LEGACY_INPUT = 'legacy_input';

    protected $fillable = ['filled_on', 'litres', 'amount_cents', 'paid_by_owner', 'payment_source_id', 'receipt_no', 'note'];

    protected function casts(): array
    {
        return [
            'filled_on' => 'date',
            'litres' => 'float',
            'amount_cents' => 'integer',
            'paid_by_owner' => 'boolean',
        ];
    }

    public function deliveryLog(): BelongsTo
    {
        return $this->belongsTo(DeliveryLog::class);
    }

    public function paymentSource(): BelongsTo
    {
        return $this->belongsTo(PaymentSource::class)->withTrashed();
    }
}
