<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Console;

use App\Domain\Customer\Models\Customer;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\CdiCustomerRateSeeder;
use Illuminate\Console\Command;
use RuntimeException;

class SeedCdiRatesCommand extends Command
{
    protected $signature = 'cargo:seed-cdi-rates
        {--company= : Source company ID, code or name}
        {--customer=CDI : Destination customer ID or exact name in the same company}
        {--dry-run : Preview counts without writing rates}';

    protected $description = 'Copy active pricing bands into the CDI customer rate card';

    public function handle(Tenant $tenant, CdiCustomerRateSeeder $seeder): int
    {
        $companyName = trim((string) $this->option('company'));
        if ($companyName === '') {
            $this->error('Supply --company with the operator whose active rate card you want to copy.');

            return self::FAILURE;
        }

        $companies = Company::query()->whereKey($companyName)->orWhere('code', $companyName)->orWhere('name', $companyName)->limit(2)->get();
        if ($companies->count() !== 1) {
            $this->error('The company must match exactly one record. Use its ID to disambiguate.');

            return self::FAILURE;
        }

        $company = $companies->sole();
        $dryRun = (bool) $this->option('dry-run');
        try {
            $report = $tenant->use($company, function () use ($company, $seeder, $dryRun): array {
                $name = trim((string) $this->option('customer'));
                $customers = Customer::query()->where(fn ($query) => $query->whereKey($name)
                    ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))->limit(2)->get();
                if ($customers->count() !== 1) {
                    throw new RuntimeException('The destination must match exactly one customer in this company. Use --customer with its ID.');
                }

                $customer = $customers->sole();
                $this->line("Source: {$company->name} ({$company->code})");
                $this->line("Destination: {$customer->name} ({$customer->id})");

                return $seeder->copyTo($customer, $dryRun);
            });
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $verb = $dryRun ? 'Would copy' : 'Copied';
        $this->info("{$verb} {$report['rates']} rate(s) in {$report['bands']} active band(s). New: {$report['new']}. Existing imports: {$report['existing']}.");

        return self::SUCCESS;
    }
}
