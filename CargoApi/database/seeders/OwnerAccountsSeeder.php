<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Services\OwnerAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;

class OwnerAccountsSeeder extends Seeder
{
    public function run(Tenant $tenant, OwnerAccounts $accounts): void
    {
        Company::query()->active()->eachById(function (Company $company) use ($tenant, $accounts): void {
            $tenant->use($company, function () use ($company, $accounts): void {
                $owners = Trucker::query()->where('status', StatusValue::Active)
                    ->where(fn (Builder $query) => $query->whereNull('user_id')
                        ->orWhereHas('user', fn (Builder $user) => $user->where('role', Role::Trucker)->whereNull('username')))
                    ->lazyById();

                $created = 0;
                $updated = 0;
                foreach ($owners as $owner) {
                    $user = $this->provision($accounts, $owner, $company);
                    if ($user?->wasRecentlyCreated) {
                        $created++;
                    } elseif ($user !== null) {
                        $updated++;
                    }
                }

                $this->command?->info("Created {$created} owner logins and added {$updated} usernames in {$company->code}.");
            });
        });
    }

    protected function provision(OwnerAccounts $accounts, Trucker $owner, Company $company): ?User
    {
        return $accounts->backfill($owner);
    }
}
