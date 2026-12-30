<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Hr\Models\Employee;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CrewCutoffDeduction extends Model
{
    use BelongsToCompany, HasUlids;

    public const KINDS = ['loan', 'cash_advance', 'other'];

    public const MAX_LOAN_TERM = 60;

    protected $fillable = [
        'employee_id', 'period_start', 'period_end', 'kind', 'amount_cents', 'note', 'recorded_by', 'payroll_scope',
        'loan_term', 'installment_number', 'loan_rate_bp', 'loan_interest_cents', 'apply_to_payroll', 'mart_loan_transition_id',
        'source_line_id',
    ];

    protected $hidden = ['company_id'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function payrollComponents(): HasMany
    {
        return $this->hasMany(PayRunLineComponent::class);
    }

    // A scheduled loan has one release, linked to the first installment.
    public function disbursement(): HasOne
    {
        return $this->hasOne(PayrollFundRequest::class, 'deduction_id')->where('status', 'disbursed');
    }

    public function payrollLabel(): string
    {
        if ($this->kind === 'cash_advance') {
            return 'Cash advance';
        }

        if ($this->loan_term === null) {
            return $this->kind === 'other' ? 'Other deduction' : 'Loan';
        }
        $name = $this->mart_loan_transition_id === null ? 'Loan' : 'Mart loan';
        if ($this->source_line_id !== null) {
            $name = 'Crew balance loan';
        }

        return "{$name} installment {$this->installment_number} of {$this->loan_term}";
    }

    protected function casts(): array
    {
        return [
            'converted_cents' => 'integer',
            'amount_cents' => 'integer', 'loan_term' => 'integer', 'installment_number' => 'integer',
            'loan_rate_bp' => 'integer', 'loan_interest_cents' => 'integer', 'apply_to_payroll' => 'boolean',
        ];
    }
}
