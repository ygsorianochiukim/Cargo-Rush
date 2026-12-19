<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Console;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\FreightRateImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SeedFreightRatesCommand extends Command
{
    protected $signature = 'cargo:seed-freight-rates
        {--company=cargorush-trucking-services : Company code for the editable rate cards}
        {--dry-run : Count the missing routes without changing the rate cards}';

    protected $description = 'Seed missing air, land and sea rates from the Road2Go 2026 catalog';

    public function handle(Tenant $tenant, FreightRateImporter $importer): int
    {
        $code = trim((string) $this->option('company'));
        $company = Company::query()->where('code', $code)->first();
        if ($company === null) {
            $this->error("No company matches code {$code}.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = $tenant->use($company, fn () => DB::transaction(fn () => $importer->seed($dryRun), 3));

        $this->info($company->name.' — Road2Go 2026 freight rates');
        $this->table(['Mode', $dryRun ? 'Would add' : 'Added', 'Existing'], $report);

        return self::SUCCESS;
    }
}
