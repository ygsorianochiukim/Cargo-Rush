<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class CrewAccountsSeeder extends Seeder
{
    public function run(Tenant $tenant, StaffAccountService $accounts): void
    {
        $this->process($tenant, $accounts, preview: false);
    }

    protected function useLocalDefaults(): bool
    {
        return app()->environment('local') && filled(config('cargo.hr.local_crew_initial_password'));
    }

    protected function process(Tenant $tenant, StaffAccountService $accounts, bool $preview, bool $summary = false): void
    {
        if (! Schema::hasColumn('users', 'temporary_password_expires_at')) {
            throw new RuntimeException('Run the employee password migration before seeding crew logins.');
        }
        if (! config('cargo.internal_driver_sign_in')) {
            if (! $preview) {
                throw new RuntimeException('Enable CARGO_INTERNAL_DRIVER_SIGN_IN before creating crew accounts.');
            }
            $this->command?->warn('Driver / Helper sign-in is disabled. Enable it before seeding.');
        }

        $company = Company::query()->active()->where('code', DriverContact::CREW_COMPANY)->first();
        if (! $company) {
            throw new RuntimeException('Expected an active company with code '.DriverContact::CREW_COMPANY.'.');
        }
        $this->command?->line(($preview ? 'Preview' : 'Seeding').' crew logins for '.$company->code.'.');

        // Count contacts before writing so the first person sharing a number cannot claim it.
        $counts = $tenant->across(fn () => Employee::query()->onStaff()->whereNotNull('contact')
            ->pluck('contact')->filter(fn ($number) => DriverContact::isValid($number))
            ->countBy(fn ($number) => DriverContact::digits($number)));

        $tenant->use($company, function () use ($accounts, $counts, $preview, $summary): void {
            $local = ! $preview && $this->useLocalDefaults();
            $totals = ['driver' => 0, 'helper' => 0, 'existing' => 0, 'missing' => 0, 'shared' => 0, 'conflict' => 0, 'initialized' => 0];
            $employees = Employee::query()->onStaff()->with([
                'jobPosition', 'company:id,code', 'user:id,email,must_change_password,temporary_password_expires_at',
            ])->lazyById();

            foreach ($employees as $employee) {
                $role = $employee->contactLoginRole();
                if (! $role) {
                    continue;
                }

                $hasNumber = DriverContact::isEmployeeNumber($employee->employee_no);
                $initialize = $local && $employee->user?->usesInternalDriverLogin()
                    && $employee->user->must_change_password && $employee->user->temporary_password_expires_at === null;
                $result = match (true) {
                    $employee->user_id !== null && ! $initialize => 'existing',
                    ! $hasNumber && ! DriverContact::isValid($employee->contact) => 'missing',
                    ! $hasNumber && $counts->get(DriverContact::digits($employee->contact)) !== 1 => 'shared',
                    $initialize => $accounts->initializeCrewPassword($employee) ? 'initialized' : 'conflict',
                    $preview => $accounts->canPrepareCrewLogin($employee) ? $role->value : 'conflict',
                    $accounts->prepareCrewLogin($employee, allowLocalPassword: $local) => $role->value,
                    default => 'conflict',
                };
                $totals[$result]++;
                if ($preview && ! $summary && $result !== 'existing') {
                    $action = $result === $role->value ? 'create' : 'skip ('.$result.')';
                    $this->command?->line($employee->employee_no.' '.$role->value.' '.$action);
                }
            }

            $this->command?->info(sprintf(
                '%s %d driver and %d helper accounts. Existing %d. Missing identifiers %d. Shared contacts without employee numbers %d. Conflicts %d.',
                $preview ? 'Would create' : 'Created', $totals['driver'], $totals['helper'], $totals['existing'],
                $totals['missing'], $totals['shared'], $totals['conflict'],
            ));
            if ($local) {
                $this->command?->info('Initialized '.$totals['initialized'].' previously unissued logins.');
            }
        });
    }
}
