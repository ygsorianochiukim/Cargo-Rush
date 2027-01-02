<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Console\Command;

final class SeedCrewPasswords extends Command
{
    protected $signature = 'cargo:seed-crew-passwords {--apply : Apply the employee default to pending crew logins}';

    protected $description = 'Preview or update pending CargoRush driver and helper passwords';

    public function handle(Tenant $tenant, StaffAccountService $accounts): int
    {
        $company = Company::query()->active()->where('code', DriverContact::CREW_COMPANY)->first();
        if (! $company || ! config('cargo.internal_driver_sign_in')) {
            $this->error('An active CargoRush company with crew sign-in enabled is required.');

            return self::FAILURE;
        }

        return $tenant->use($company, function () use ($company, $accounts): int {
            $crew = Employee::query()->onStaff()->whereNotNull('user_id')
                ->with(['user', 'driver', 'company', 'jobPosition'])->get()
                ->filter(fn (Employee $employee) => $accounts->canInitializeCrewPassword($employee));
            $this->info("{$company->code} has {$crew->count()} pending crew accounts needing the default password.");
            if (! $this->option('apply') || $crew->isEmpty()) {
                return self::SUCCESS;
            }

            if (! $this->confirm('Replace these temporary passwords with the shared employee default?')) {
                return self::FAILURE;
            }

            $issued = 0;
            foreach ($crew as $employee) {
                if ($accounts->initializeCrewPassword($employee)) {
                    $issued++;
                }
            }
            $this->info("Issued {$issued} temporary passwords. Each must be changed at first sign-in.");
            if ($issued !== $crew->count()) {
                $this->warn('Some accounts changed during setup. Run the preview again.');
            }

            return self::SUCCESS;
        });
    }
}
