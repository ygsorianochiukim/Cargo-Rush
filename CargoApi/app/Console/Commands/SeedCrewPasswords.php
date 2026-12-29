<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

final class SeedCrewPasswords extends Command
{
    protected $signature = 'cargo:seed-crew-passwords {--apply : Prompt for a temporary password and issue it once}';

    protected $description = 'Preview or initialize unissued CargoRush driver and helper passwords';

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
            $this->info("{$company->code} has {$crew->count()} crew accounts awaiting a first password.");
            if (! $this->option('apply') && $crew->isNotEmpty()) {
                $this->warn('These accounts need a password before sign-in. Issue individual passwords through HR or run php artisan db:seed --class=CrewDefaultPasswordSeeder --force for supervised group setup.');
            }
            if (! $this->option('apply') || $crew->isEmpty()) {
                return self::SUCCESS;
            }

            if (! $this->input->isInteractive()) {
                $this->error('Run --apply from an interactive terminal.');

                return self::FAILURE;
            }
            $this->warn('Anyone with this password and a crew login ID can claim that account for the next hour. Use individual HR passwords where possible.');
            $password = $this->secret('Temporary crew password', false);
            if (! is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72
                || trim($password) !== $password || str_contains($password, "\0") || Hash::isHashed($password)
                || $password === config('cargo.hr.default_password')
                || $password !== $this->secret('Confirm temporary crew password', false)) {
                $this->error('Enter matching passwords of at least 12 characters and at most 72 bytes. The legacy staff default is blocked.');

                return self::FAILURE;
            }

            $issued = 0;
            foreach ($crew as $employee) {
                if ($accounts->initializeCrewPassword($employee, $password)) {
                    $issued++;
                }
            }
            $this->info("Issued {$issued} temporary passwords. Each expires in one hour and must be changed at first sign-in.");
            if ($issued !== $crew->count()) {
                $this->warn('Some accounts changed during setup. Run the preview again.');
            }

            return self::SUCCESS;
        });
    }
}
