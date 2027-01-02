<?php

declare(strict_types=1);

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    app(CompanyProvisioner::class)->provision($this->company);
    $this->actingAs(User::factory()->create(['role' => 'treasury']));
    $this->url = '/api/v1/finance/coop/dashboard';
    $this->employee = Employee::create([
        'employee_no' => 'EMP-999', 'first_name' => 'Ana', 'last_name' => 'Cruz',
        'position' => 'Office Staff', 'contact' => '0917 555 0199', 'hired_on' => '2026-01-02', 'status' => 'active',
    ]);
    $this->line = function (string $status, string $date, string $reference) {
        $run = PayRun::create([
            'reference' => $reference, 'status' => $status, 'period_start' => $date, 'period_end' => $date, 'pay_date' => $date,
        ]);

        return $run->lines()->create([
            'employee_id' => $this->employee->id, 'name' => 'Ana Cruz', 'employee_no' => 'EMP-999',
        ]);
    };
    $this->credit = fn (string $kind, int $amount, ?string $line = null) => StoreCredit::create([
        'employee_id' => $this->employee->id, 'kind' => $kind, 'charged_on' => '2026-12-17',
        'amount_cents' => $amount, 'pay_run_line_id' => $line,
    ]);
});

it('separates partial principal and interest from approved, draft and unrelated payroll entries', function (): void {
    $loan = CrewCutoffDeduction::create([
        'employee_id' => $this->employee->id, 'kind' => 'loan', 'period_start' => '2026-12-01', 'period_end' => '2026-12-15',
        'amount_cents' => 54000, 'loan_interest_cents' => 4000, 'installment_number' => 1, 'loan_term' => 2,
    ]);
    $payment = ['kind' => 'deduction', 'name' => 'Loan installment 1 of 2', 'crew_cutoff_deduction_id' => $loan->id];
    $paid = ($this->line)('paid', '2026-12-17', 'PAY-1');
    $paid->components()->create([...$payment, 'amount_cents' => 2000, 'loan_interest_cents' => 2000]);
    $paid->components()->create(['kind' => 'deduction', 'name' => 'Cash advance', 'added_by_hand' => true, 'amount_cents' => 3500]);
    $paid->components()->create(['kind' => 'deduction', 'name' => 'Cash advance', 'amount_cents' => 5000]);
    $approved = ($this->line)('approved', '2026-12-30', 'PAY-2');
    $approved->components()->create([...$payment, 'amount_cents' => 52000, 'loan_interest_cents' => 2000]);
    $draft = ($this->line)('draft', '2027-01-10', 'PAY-3');
    $draft->components()->create([...$payment, 'amount_cents' => 3000, 'loan_interest_cents' => 1000]);

    $this->getJson($this->url.'?per_page=1')->assertOk()
        ->assertJsonPath('data.paid.count', 2)->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.paid.amount_cents', 7000)->assertJsonPath('data.paid.principal_cents', 5000)
        ->assertJsonPath('data.paid.interest_cents', 2000)->assertJsonPath('data.approved.amount_cents', 52000);
    $this->getJson($this->url.'?interest_only=1')->assertOk()->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.principal_cents', 0)->assertJsonPath('data.entries.0.interest_cents', 2000)
        ->assertJsonPath('data.entries.0.employee', 'Ana Cruz')->assertJsonPath('data.entries.0.reference', 'PAY-1')
        ->assertJsonPath('data.entries.0.remaining_cents', 52000);
    $this->getJson($this->url.'?status=approved&kind=loan')->assertOk()
        ->assertJsonPath('data.entries.0.principal_cents', 50000)->assertJsonPath('data.entries.0.interest_cents', 2000)
        ->assertJsonPath('data.entries.0.reference', 'PAY-2');
    $this->getJson($this->url.'?month=2027-01')->assertOk()->assertJsonCount(0, 'data.entries');
    $approved->payRun->update(['status' => PayRun::PAID]);
    $this->getJson($this->url.'?kind=loan')->assertOk()
        ->assertJsonPath('data.paid.principal_cents', 50000)->assertJsonPath('data.paid.interest_cents', 4000)
        ->assertJsonPath('data.entries.0.remaining_cents', 0)->assertJsonPath('data.approved.count', 0);
    $this->assertDatabaseCount('company_cash_flow_movements', 0);
});

it('includes Mart payments once and excludes charges, conversions and deleted entries', function (): void {
    ($this->credit)('payment', 1500);
    ($this->credit)('payment', 2000)->delete();
    ($this->credit)('charge', 8900);
    ($this->credit)('loan_transfer', 1000);
    $line = ($this->line)('paid', '2026-12-18', 'PAY-MART');
    $line->update(['store_deduction_cents' => 1000]);
    ($this->credit)('payment', 1000, $line->id);
    $this->getJson($this->url.'?kind=mart')->assertOk()->assertJsonCount(2, 'data.entries')
        ->assertJsonPath('data.paid.amount_cents', 2500)->assertJsonPath('data.paid.interest_cents', 0)
        ->assertJsonPath('data.entries.0.reference', 'PAY-MART')->assertJsonPath('data.entries.1.employee', 'Ana Cruz');
});

it('protects employee names and excludes other companies', function (): void {
    $credit = ($this->credit)('payment', 5000);
    $other = $this->makeCompany('Another company');
    DB::table('store_credits')->where('id', $credit->id)->update(['company_id' => $other->id]);
    ($this->credit)('payment', 2000);
    $this->actingAs(User::factory()->create(['role' => 'hr-officer']))->getJson($this->url)->assertForbidden();
    $role = Role::create(['key' => 'finance-reader', 'name' => 'Finance reader', 'status' => 'active']);
    $role->permissions()->attach(Permission::query()->where('key', 'finance.view')->sole());
    $this->actingAs(User::factory()->create(['role' => $role->key]))->getJson($this->url)
        ->assertOk()->assertJsonPath('data.paid.amount_cents', 2000)->assertJsonPath('data.can_see_names', false)
        ->assertJsonPath('data.entries.0.employee', null);
    $this->getJson($this->url.'?month=2026-19&kind=unknown&status=draft')->assertUnprocessable();
});
