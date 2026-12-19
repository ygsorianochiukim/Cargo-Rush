<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Console;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\SafeexpressRateImporter;
use Illuminate\Console\Command;
use RuntimeException;

class LoadSafeexpressRatesCommand extends Command
{
    protected $signature = 'cargo:load-safeexpress-rates
        {--company=cargorush-trucking-services : Company code for the Cagayan warehouse rate card}';

    protected $description = 'Add the March 2026 Cagayan warehouse route rates to Safeexpress';

    public function handle(Tenant $tenant, SafeexpressRateImporter $importer): int
    {
        $company = Company::query()->active()->where('code', $this->option('company'))->first();
        if ($company === null) {
            $this->error('Choose an active company by its exact code.');

            return self::FAILURE;
        }

        try {
            $added = $tenant->use($company, fn () => $importer->seed($company));
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info("Added {$added} Safeexpress route rates for {$company->name}.");

        return self::SUCCESS;
    }
}
