<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\ContractService;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Payroll\Services\StoreCreditService;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PayrollSandbox
{
    public const CODE = 'payroll-sandbox';

    public const EMAIL = 'payroll-sandbox@cargorush.test';

    public function __construct(
        private readonly Tenant $tenant,
        private readonly ContractService $contracts,
        private readonly PayrollService $payroll,
        private readonly StoreCreditService $store,
    ) {}

    /** @return array{period: PayPeriod, password: ?string} */
    public function prepare(): array
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The payroll sandbox is available only in local or testing environments.');
        }

        return DB::transaction(function (): array {
            $today = now('Asia/Manila')->startOfDay();
            $company = Company::withTrashed()->where('code', self::CODE)->first();
            $admin = User::acrossCompanies()->where('email', self::EMAIL)->first();

            if ($company !== null || $admin !== null) {
                if ($company === null || $company->trashed() || ! $company->isActive()
                    || $company->name !== 'Payroll Sandbox' || $admin?->company_id !== $company->id) {
                    throw new RuntimeException('The demo company code or email is already in use.');
                }

                $calendar = $company->payrollCalendar();
                $cutoff = array_key_first($company->payroll_pay_dates ?? []);

                return ['period' => $calendar->justClosed($cutoff === null ? $today : Carbon::parse($cutoff)->addDay()), 'password' => null];
            }

            $company = Company::create([
                'name' => 'Payroll Sandbox', 'code' => self::CODE, 'status' => 'active',
                'payroll_cutoff_days' => [15, 31], 'payroll_auto_drafts' => true,
                'payroll_benefits_enabled' => false,
            ]);
            $period = $company->payrollCalendar()->justClosed($today);
            $company->forceFill([
                'payroll_pay_dates' => [$period->end->toDateString() => $today->toDateString()],
                'payroll_deduction_settings' => [
                    'mart_loan_term' => 2,
                    'loan_rates' => [['term' => 2, 'rate_bp' => 200]],
                ],
            ])->saveOrFail();

            $password = Str::random(22);
            $this->tenant->use($company, fn () => $this->seed($period, $password));

            return ['period' => $period, 'password' => $password];
        });
    }

    private function seed(PayPeriod $period, string $password): void
    {
        (new RoleSeeder)->run();
        (new ChartOfAccountsSeeder)->run();

        $admin = User::create([
            'name' => 'Payroll Sandbox Admin', 'email' => self::EMAIL, 'password' => $password,
            'role' => Role::Administrator,
        ]);

        $driver = Driver::create([
            'name' => 'Nico Demo', 'role' => CrewRole::Driver, 'employment' => CrewEmployment::Company,
            'licence_no' => 'SANDBOX-LIC-001', 'licence_expiry' => $period->end->copy()->addYears(3),
            'birth_date' => '1990-01-01', 'status' => 'available',
        ]);
        $helper = Driver::create([
            'name' => 'Mila Demo', 'role' => CrewRole::Helper, 'employment' => CrewEmployment::Company,
            'birth_date' => '1992-01-01', 'status' => 'available',
        ]);

        $office = $this->employee('SANDBOX-001', 'Ari', 'Office staff', PayBasis::Monthly, 2_000_000, $period);
        $loanCase = $this->employee('SANDBOX-002', 'Nico', 'Driver', PayBasis::PerTrip, 150_000, $period, $driver);
        $martCase = $this->employee('SANDBOX-003', 'Mila', 'Helper', PayBasis::PerTrip, 120_000, $period, $helper);

        $nextStart = $period->end->copy()->addDay();
        foreach ([$period->start, $nextStart] as $start) {
            foreach ([1, 4] as $offset) {
                $trip = Trip::create([
                    'reference' => 'SANDBOX-TRIP-'.$start->toDateString().'-'.$offset,
                    'origin' => 'Davao City', 'destination' => 'Tagum City',
                    'cargo' => 'Demo shipment', 'weight_kg' => 2000, 'driver_id' => $driver->id,
                    'status' => 'delivered', 'scheduled_at' => $start->copy()->addDays($offset)->setTime(9, 0),
                ]);
                $trip->setHelpers([$helper->id]);
            }
        }

        $this->payroll->scheduleCrewLoan($loanCase, $period, [
            'kind' => 'loan', 'amount_cents' => 400_000, 'recorded_by' => $admin->id, 'note' => 'Demo: loan above the cutoff limit',
        ], 2);
        $this->payroll->recordCashAdvance($office, $period, [
            'kind' => 'cash_advance', 'amount_cents' => 100_000, 'recorded_by' => $admin->id,
            'period_start' => $period->start->toDateString(), 'period_end' => $period->end->toDateString(),
        ]);
        $this->payroll->recordCashAdvance($martCase, $period, [
            'kind' => 'cash_advance', 'amount_cents' => 30_000, 'recorded_by' => $admin->id,
            'period_start' => $period->start->toDateString(), 'period_end' => $period->end->toDateString(),
        ]);
        $this->store->record($office, ['amount_cents' => 50_000, 'description' => 'Demo Mart purchase below the limit', 'charged_on' => $period->end->toDateString()], $admin->id);
        $this->store->record($martCase, ['amount_cents' => 150_000, 'description' => 'Demo Mart purchase above the combined limit', 'charged_on' => $period->end->toDateString()], $admin->id);
    }

    private function employee(string $number, string $name, string $position, PayBasis $basis, int $rate, PayPeriod $period, ?Driver $driver = null): Employee
    {
        $employee = Employee::create([
            'employee_no' => $number, 'first_name' => $name, 'last_name' => 'Demo', 'position' => $position,
            'contact' => '0917 555 0100', 'status' => 'active', 'employment_type' => 'regular',
            'driver_id' => $driver?->id, 'hired_on' => $period->start->toDateString(),
        ]);
        $this->contracts->open($employee, $basis, $rate, $employee->hired_on);

        return $employee;
    }
}
