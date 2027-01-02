<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Asset\Models\Asset;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\PaySchedule;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use BelongsToCompany, HasUlids, SoftDeletes;

    protected $fillable = [
        'category_id', 'truck_id', 'trip_id', 'vehicle_id', 'driver_id', 'supplier_id', 'asset_id',
        'payment_source_id', 'cash_flow_payment_source', 'pay_schedule', 'ledger_entry_id', 'date', 'amount_cents', 'currency', 'is_vatable',
        'payee', 'reference', 'note', 'status', 'recorded_by', 'scheduled_expense_id', 'scheduled_due_on', 'rent_period',
        'is_credit_card_charge', 'budget_subcategory',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'scheduled_due_on' => 'date',
            'amount_cents' => 'integer',
            'is_vatable' => 'boolean',
            'is_credit_card_charge' => 'boolean',
            'pay_schedule' => PaySchedule::class,
            'status' => StatusValue::class,
        ];
    }

    // Bind the archive confirmation to the expense and payment the user reviewed.
    public function archiveVersion(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->updated_at?->getTimestamp(), $this->status, $this->date?->toDateString(),
            $this->category_id, $this->amount_cents, $this->currency, $this->reference, $this->payee,
            $this->supplier_id, $this->cash_flow_payment_id, $this->cash_flow_payment_source,
        ], JSON_THROW_ON_ERROR));
    }

    public function vatCents(int $rateBp): int
    {
        if (! $this->is_vatable || $rateBp <= 0) {
            return 0;
        }

        $amount = (int) $this->amount_cents;

        return $amount - intdiv($amount * 10_000 + intdiv(10_000 + $rateBp, 2), 10_000 + $rateBp);
    }

    public function creditCardLabel(): ?string
    {
        return $this->is_credit_card_charge ? $this->paymentSource?->label() : null;
    }

    public function paidWith(): ?string
    {
        $source = match ($this->cash_flow_payment_source) {
            'cash_on_hand' => 'Cash on hand',
            'savings' => 'Savings',
            'checking' => 'Checking',
            default => $this->is_credit_card_charge ? null : $this->paymentSource?->label(),
        };

        if ($this->is_credit_card_charge) {
            return $this->status === StatusValue::Active && $source !== null
                ? 'Credit card · settled from '.$source
                : 'Credit card';
        }

        return $source;
    }

    public function paymentSource(): BelongsTo
    {
        return $this->belongsTo(PaymentSource::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function truck(): BelongsTo
    {
        return $this->belongsTo(Truck::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function scopeCounted(Builder $query): Builder
    {
        // A card purchase is already an expense while its payment is pending in Payables.
        return $query->where(static fn (Builder $expenses) => $expenses
            ->where('status', StatusValue::Active->value)
            ->orWhere(static fn (Builder $charges) => $charges
                ->where('status', StatusValue::Pending->value)
                ->where('is_credit_card_charge', true)));
    }

    public function scopeOverhead(Builder $query): Builder
    {
        return $query->whereNull('truck_id');
    }
}
