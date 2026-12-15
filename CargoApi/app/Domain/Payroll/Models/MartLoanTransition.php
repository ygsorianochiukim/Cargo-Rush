<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MartLoanTransition extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = [
        'employee_id', 'pay_run_line_id', 'recorded_by', 'principal_cents', 'deduction_limit_cents',
        'scheduled_debt_cents', 'loan_term', 'loan_rate_bp',
    ];

    protected $casts = [
        'principal_cents' => 'integer', 'deduction_limit_cents' => 'integer', 'scheduled_debt_cents' => 'integer',
        'loan_term' => 'integer', 'loan_rate_bp' => 'integer',
    ];

    public function payRunLine(): BelongsTo
    {
        return $this->belongsTo(PayRunLine::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(CrewCutoffDeduction::class)->orderBy('installment_number');
    }
}
