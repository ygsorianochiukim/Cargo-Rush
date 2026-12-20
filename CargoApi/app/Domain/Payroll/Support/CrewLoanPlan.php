<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Support;

final class CrewLoanPlan
{
    public const RATE_BP = 300;

    /** @param array<string, int> $sources Unpaid principal by deduction ID. */
    public static function make(array $sources, int $mart, int $term): ?array
    {
        $principal = array_sum($sources) + $mart;
        if ($principal === 0) {
            return null;
        }

        $term = min($term, $principal);
        // Round the accumulated flat interest once, then distribute residual
        // centavos to the final installments without changing either total.
        $interest = intdiv($principal * self::RATE_BP * $term + 5000, 10000);
        $total = $principal + $interest;
        $payments = [];
        for ($i = 1; $i <= $term; $i++) {
            $amount = intdiv($total, $term) + (int) ($i > $term - $total % $term);
            $fee = intdiv($interest, $term) + (int) ($i > $term - $interest % $term);
            $payments[] = ['amount_cents' => $amount, 'interest_cents' => $fee];
        }

        return [
            'sources' => $sources, 'mart_cents' => $mart, 'principal_cents' => $principal,
            'interest_cents' => $interest, 'total_cents' => $total, 'term' => $term,
            'rate_bp' => self::RATE_BP, 'payments' => $payments,
        ];
    }
}
