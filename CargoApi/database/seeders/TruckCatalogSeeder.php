<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;

class TruckCatalogSeeder extends Seeder
{
    public function run(Tenant $tenant): void
    {
        Company::query()->eachById(function (Company $company) use ($tenant): void {
            $tenant->use($company, function (): void {
                $this->call([TruckCategorySeeder::class, TruckSizeSeeder::class]);
            });
        });
    }
}
