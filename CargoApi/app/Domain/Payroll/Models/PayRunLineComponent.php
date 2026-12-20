<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Shared\Enums\PayComponentKind;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayRunLineComponent extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = [
        'pay_run_line_id', 'pay_component_id', 'name', 'kind', 'taxable', 'amount_cents',
        'added_by_hand', 'loan_interest_cents', 'crew_cutoff_deduction_id',
    ];

    protected function casts(): array
    {
        return [
            'kind' => PayComponentKind::class,
            'taxable' => 'boolean',
            'amount_cents' => 'integer',
            'added_by_hand' => 'boolean',
            'loan_interest_cents' => 'integer',
        ];
    }

    public function scopeCommitted(Builder $query): Builder
    {
        return $query->whereHas('line', fn ($line) => $line->where(fn ($q) => $q
            ->whereHas('payRun', fn ($run) => $run->whereIn('status', [PayRun::APPROVED, PayRun::PAID]))
            ->orWhere('crew_loan->issued_at_setup', true)));
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayRunLine::class, 'pay_run_line_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayComponent::class, 'pay_component_id');
    }

    public function cutoffDeduction(): BelongsTo
    {
        return $this->belongsTo(CrewCutoffDeduction::class, 'crew_cutoff_deduction_id');
    }

    public function isEarning(): bool
    {
        return $this->kind === PayComponentKind::Earning;
    }

    public function isScheduledDebt(): bool
    {
        return $this->kind === PayComponentKind::Deduction
            && ($this->crew_cutoff_deduction_id !== null || ($this->pay_component_id === null
                && ! $this->added_by_hand
                && ($this->name === 'Cash advance' || str_starts_with($this->name, 'Loan installment ')
                    || str_starts_with($this->name, 'Mart loan installment '))));
    }
}
