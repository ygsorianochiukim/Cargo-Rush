<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Support;

use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Tenancy\Models\Company;

final class PayrollDeductionSettings
{
    public const MAX_AMOUNT_CENTS = 100_000_000;

    public const MAX_RATE_BP = 10_000;

    public static function for(?Company $company): array
    {
        return [
            'loan_max_cutoffs' => CrewCutoffDeduction::MAX_LOAN_TERM,
            'loan_max_amount_cents' => self::MAX_AMOUNT_CENTS,
            'loan_rates' => [],
            'cash_advance_max_amount_cents' => self::MAX_AMOUNT_CENTS,
            'apply_crew_cash_advances' => false,
            ...($company?->payroll_deduction_settings ?? []),
        ];
    }
}
