<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BudgetCategories
{
    /** @return array<string, list<string>> */
    public static function for(Company $company): array
    {
        return array_replace(
            array_fill_keys(array_keys(CashFlowFunds::PAYMENT_SOURCES), ['Operational', 'Loans', 'Cash Advance', 'Others']),
            $company->budget_subcategories ?? [],
        );
    }

    // Keep the selected label on each transaction so later renames do not rewrite history.
    public static function check(Company $company, string $source, string $name): void
    {
        if (! in_array($name, self::for($company)[$source] ?? [], true)) {
            throw ValidationException::withMessages(['budget_subcategory' => 'Choose a current subcategory for this account.']);
        }
    }

    public static function save(string $companyId, string $source, string $name, ?string $previous): array
    {
        return DB::transaction(function () use ($companyId, $source, $name, $previous): array {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $categories = self::for($company);
            $options = $categories[$source];
            if ($previous !== null) {
                self::check($company, $source, $previous);
            }
            $name = Str::squish($name);
            if ($name === '') {
                throw ValidationException::withMessages(['name' => 'Enter a subcategory name.']);
            }
            foreach ($options as $option) {
                if ($option !== $previous && Str::lower($option) === Str::lower($name)) {
                    throw ValidationException::withMessages(['name' => 'This account already has that subcategory.']);
                }
            }
            if ($previous === null) {
                $options[] = $name;
            } else {
                $options[array_search($previous, $options, true)] = $name;
            }
            $categories[$source] = $options;
            $company->forceFill(['budget_subcategories' => $categories])->saveOrFail();

            return $categories;
        }, 3);
    }
}
