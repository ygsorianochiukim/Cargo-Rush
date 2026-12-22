<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Console;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\ContisRateCardSeeder;
use Illuminate\Console\Command;

class LoadContisCardCommand extends Command
{
    protected $signature = 'cargo:load-contis-card
        {--customer-only : Install only the independent Contis quotation card}
        {--company= : The company to load the card into, by name or ID}';

    protected $description = "Move general rates to Dry Goods and load Conti's Freezer / Reefer rates";

    public function handle(Tenant $tenant, ContisRateCardSeeder $seeder): int
    {
        $target = (string) $this->option('company');

        if ($target === '') {
            $this->error('Specify the target company with --company.');

            return self::FAILURE;
        }

        $companies = Company::query()->where('id', $target)->orWhere('name', $target)->limit(2)->get();

        if ($companies->count() !== 1) {
            $this->error('The company must match exactly one record. Use its ID to disambiguate.');

            return self::FAILURE;
        }

        $company = $companies->sole();
        if ($this->option('customer-only')) {
            $added = $tenant->use($company, fn () => $seeder->installCustomer($tenant));
            $this->info("Added {$added} Contis rates for {$company->name}.");

            return self::SUCCESS;
        }

        $tenant->use($company, fn () => $seeder->run($tenant));

        $this->info("Loaded Conti's Freezer / Reefer card and categorized the existing general rates as Dry Goods for {$company->name}.");

        return self::SUCCESS;
    }
}
