<?php

declare(strict_types=1);

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\ContractService;
use App\Domain\Payroll\Models\MartLoanTransition;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\Demo\PayrollSandbox;
use Illuminate\Support\Carbon;

it('automates only sandbox drafts and exercises payroll debt and Mart conversion', function (): void {
    $this->travelTo(Carbon::parse('2026-12-11 12:00', 'Asia/Manila'));
    $this->company->update([
        'payroll_auto_drafts' => true, 'payroll_cutoff_days' => [15, 31],
        'payroll_pay_dates' => ['2026-11-30' => '2026-12-11'],
    ]);
    $employee = Employee::create([
        'employee_no' => 'REGULAR-01', 'first_name' => 'Regular', 'last_name' => 'Employee',
        'position' => 'Office Staff', 'contact' => '0917 555 0111', 'status' => 'active', 'hired_on' => '2026-11-01',
    ]);
    app(ContractService::class)->open($employee, PayBasis::Monthly, 2_000_000, $employee->hired_on);

    $this->artisan('cargo:demo-payroll', ['--sandbox' => true])->assertSuccessful();
    $this->artisan('cargo:demo-payroll', ['--sandbox' => true])->assertSuccessful();
    expect(PayRun::count())->toBe(0);

    $company = Company::query()->where('code', PayrollSandbox::CODE)->sole();
    app(Tenant::class)->use($company, function (): void {
        $runs = PayRun::with('lines')->get()->keyBy('scope');
        expect($runs)->toHaveCount(2)->and($runs->pluck('status')->unique()->all())->toBe(['draft']);
        $office = $runs['office']->lines->sole();
        $crew = $runs['crew']->lines->keyBy('employee_no');
        expect($office->store_deduction_cents)->toBe(50_000)
            ->and($crew['SANDBOX-002']->component_deductions_cents)->toBe(150_000)
            ->and($crew['SANDBOX-002']->debt_carried_forward_cents)->toBe(58_000)
            ->and($crew['SANDBOX-003']->store_deduction_cents)->toBe(0)
            ->and(MartLoanTransition::query()->count())->toBe(0);

        app(PayrollService::class)->approve($runs['crew']);
        $conversion = MartLoanTransition::query()->sole();
        expect($conversion->principal_cents)->toBe(150_000)
            ->and($conversion->installments()->first()->period_start)->toBe('2026-12-01');
    });

    $this->travelTo(Carbon::parse('2026-12-17 12:00', 'Asia/Manila'));
    $this->artisan('cargo:payroll-drafts', ['--company' => PayrollSandbox::CODE])->assertSuccessful();
    app(Tenant::class)->use($company, function (): void {
        $crew = PayRun::query()->where('scope', 'crew')->whereDate('period_end', '2026-12-15')->sole()->lines->keyBy('employee_no');
        expect($crew['SANDBOX-002']->component_deductions_cents)->toBe(150_000)
            ->and($crew['SANDBOX-002']->debt_carried_forward_cents)->toBe(112_000)
            ->and($crew['SANDBOX-003']->component_deductions_cents)->toBe(78_000);
    });
});
