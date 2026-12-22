<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

class ContisCustomerRateSeeder extends Seeder
{
    public function run(Tenant $tenant, ContisRateCardSeeder $card): void
    {
        $company = Company::query()->active()->where('code', 'cargorush-trucking-services')->first();
        if (! $company) {
            throw new RuntimeException('An active company with code cargorush-trucking-services is required.');
        }

        $added = $tenant->use($company, fn () => $card->installCustomer($tenant));
        $this->command?->info($added === 0
            ? "Contis already has rates at {$company->name}. No changes made."
            : "Added {$added} Contis rates for {$company->name}.");
    }
}
