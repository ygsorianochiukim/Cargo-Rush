<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Tenancy\Support\Tenant;

final class LiveCrewAccountsSeeder extends CrewAccountsSeeder
{
    public function preview(Tenant $tenant, StaffAccountService $accounts, bool $summary = false): void
    {
        $this->process($tenant, $accounts, preview: true, summary: $summary);
    }
}
