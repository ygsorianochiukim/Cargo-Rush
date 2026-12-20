<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PayrollDeductionSettingsController extends ApiController
{
    public function show(Tenant $tenant): JsonResponse
    {
        return $this->payload(PayrollDeductionSettings::for($tenant->company()));
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $settings = $request->validate([
            'loan_max_cutoffs' => ['required', 'integer', 'min:1', 'max:'.CrewCutoffDeduction::MAX_LOAN_TERM],
            'loan_max_amount_cents' => ['required', 'integer', 'min:1', 'max:'.PayrollDeductionSettings::MAX_AMOUNT_CENTS],
            'loan_rates' => ['present', 'array', 'list', 'max:'.CrewCutoffDeduction::MAX_LOAN_TERM],
            'loan_rates.*' => ['required', 'array:term,rate_bp'],
            'loan_rates.*.term' => ['required', 'integer', 'distinct', 'min:1', 'max:'.CrewCutoffDeduction::MAX_LOAN_TERM],
            'loan_rates.*.rate_bp' => ['required', 'integer', 'min:0', 'max:'.PayrollDeductionSettings::MAX_RATE_BP],
            'cash_advance_max_amount_cents' => ['required', 'integer', 'min:1', 'max:'.PayrollDeductionSettings::MAX_AMOUNT_CENTS],
            'apply_crew_cash_advances' => ['required', 'boolean'],
            'mart_loan_term' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.CrewCutoffDeduction::MAX_LOAN_TERM],
            'crew_loan_term' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.CrewCutoffDeduction::MAX_LOAN_TERM],
        ]);
        $rates = collect($settings['loan_rates'])->sortBy('term')->map(fn (array $row): array => [
            'term' => (int) $row['term'], 'rate_bp' => (int) $row['rate_bp'],
        ])->values();
        if ($rates->contains(fn (array $row): bool => $row['term'] > (int) $settings['loan_max_cutoffs'])) {
            throw ValidationException::withMessages(['loan_rates' => 'Each rate must be within the maximum loan term.']);
        }

        $company = $tenant->company();
        $crewTerm = array_key_exists('crew_loan_term', $settings)
            ? $settings['crew_loan_term'] : PayrollDeductionSettings::for($company)['crew_loan_term'];
        if ($crewTerm !== null && (int) $crewTerm > (int) $settings['loan_max_cutoffs']) {
            throw ValidationException::withMessages(['crew_loan_term' => 'Choose a crew repayment term within the maximum loan term.']);
        }
        $conversionTerm = array_key_exists('mart_loan_term', $settings)
            ? $settings['mart_loan_term']
            : PayrollDeductionSettings::for($company)['mart_loan_term'];
        if ($conversionTerm !== null && (int) $conversionTerm > (int) $settings['loan_max_cutoffs']) {
            throw ValidationException::withMessages(['mart_loan_term' => 'The Mart conversion term must be within the maximum loan term.']);
        }

        $company->forceFill(['payroll_deduction_settings' => [
            'loan_max_cutoffs' => (int) $settings['loan_max_cutoffs'],
            'loan_max_amount_cents' => (int) $settings['loan_max_amount_cents'],
            'loan_rates' => $rates->all(),
            'cash_advance_max_amount_cents' => (int) $settings['cash_advance_max_amount_cents'],
            'apply_crew_cash_advances' => (bool) $settings['apply_crew_cash_advances'],
            'mart_loan_term' => $conversionTerm === null ? null : (int) $conversionTerm,
            'crew_loan_term' => $crewTerm === null ? null : (int) $crewTerm,
        ]])->saveOrFail();

        return $this->payload(PayrollDeductionSettings::for($company));
    }
}
