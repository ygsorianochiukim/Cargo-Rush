<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\MartLoanTransition;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLineTrip;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Services\StatutoryDeductions;
use App\Domain\Trip\Models\Trip;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(NavigationSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(FleetSeeder::class);
    $this->seed(ChartOfAccountsSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();

    $this->hire = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/employees', [
            'first_name' => 'Elena',
            'last_name' => 'Bautista',
            'position' => 'Office Staff',
            'department' => 'Administration',
            'contact' => '0917 555 0199',
            'hired_on' => '2026-01-05',
            'amount_cents' => 3_000_000,
            'sss_enrolled' => true,
            'philhealth_enrolled' => true,
            'pagibig_enrolled' => true,
            'withholding_tax_enabled' => true,
            ...$overrides,
        ])->assertCreated()->json('data');

    $this->hireDriver = function (): Employee {
        $driver = Driver::create([
            'name' => 'Marco Villanueva',
            'licence_no' => 'N01-23-456789',
            'licence_expiry' => '2029-08-31',
            'status' => 'available',
        ]);

        $employee = Employee::create([
            'employee_no' => 'EMP-9001',
            'first_name' => 'Marco',
            'last_name' => 'Villanueva',
            'position' => 'Driver',
            'contact' => '0917 555 0123',
            'hired_on' => '2026-01-05',
            'status' => 'active',
            'driver_id' => $driver->id,
            'sss_enrolled' => true,
            'philhealth_enrolled' => true,
            'pagibig_enrolled' => true,
            'withholding_tax_enabled' => true,
        ]);

        payContract($employee, 'per_trip', 150_000);

        return $employee->refresh();
    };

    $this->haul = function (string $date, string $driverId): Trip {
        static $n = 0;

        return Trip::create([
            'reference' => 'TRIP-INT-'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT),
            'origin' => 'Davao City',
            'destination' => 'Tagum City',
            'cargo' => 'Assorted',
            'weight_kg' => 2000,
            'driver_id' => $driverId,
            'status' => 'delivered',
            'scheduled_at' => $date.' 07:00:00',
        ]);
    };

    $this->open = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/payroll', [
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-15',
            'pay_date' => '2026-09-15',
            ...$overrides,
        ]);

    $this->approve = fn (string $id) => $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$id}/approve");
    $this->pay = fn (string $id) => $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$id}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational']);
    $this->adjust = fn (array $run, array $changes) => $this->actingAs($this->admin)
        ->patchJson("/api/v1/payroll/{$run['id']}/lines/{$run['lines'][0]['id']}", $changes);
});

describe('the withholding tables', function (): void {
    it('withholds ₱10,937.45 on ₱60,000 of semi-monthly taxable pay', function (): void {
        $tax = app(StatutoryDeductions::class)->for(
            monthlyBasicCents: 12_000_000,
            periodGrossCents: 6_000_000,
            index: 0,
            count: 2,
            enrolled: ['sss' => false, 'philhealth' => false, 'pagibig' => false],
        )['withholding_tax'];

        expect($tax)->toBe(1_093_745);
    });

    it('taxes a single-cutoff ₱50,000 month on the monthly table', function (): void {
        config(['cargo.payroll.runs_per_month' => 1]);

        ($this->hire)(['amount_cents' => 5_000_000]);

        $line = ($this->open)(['period_start' => '2026-09-01', 'period_end' => '2026-09-30'])
            ->assertCreated()->json('data.lines.0');

        expect($line['sss_cents'])->toBe(175_000)
            ->and($line['philhealth_cents'])->toBe(125_000)
            ->and($line['pagibig_cents'])->toBe(20_000)
            ->and($line['withholding_tax_cents'])->toBe(456_840);
    });

    it('comes to the same month on two semi-monthly payslips, within a centavo or so', function (): void {
        ($this->hire)(['amount_cents' => 5_000_000]);

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['withholding_tax_cents'])->toBe(228_410);
    });

    it('annualises a three-cutoff run through the monthly table', function (): void {
        $tax = app(StatutoryDeductions::class)->for(
            monthlyBasicCents: 3_000_000,
            periodGrossCents: 1_000_000,
            index: 0,
            count: 3,
            enrolled: ['sss' => false, 'philhealth' => false, 'pagibig' => false],
        )['withholding_tax'];

        expect($tax)->toBe(45_835);
    });

    it('takes the 2025 SSS rate and ceiling', function (): void {
        $deductions = app(StatutoryDeductions::class);

        expect($deductions->for(10_000_000, 5_000_000, 0, 1)['sss'])->toBe(175_000)
            ->and($deductions->for(300_000, 300_000, 0, 1)['sss'])->toBe(25_000)
            ->and($deductions->for(0, 0, 0, 1)['sss'])->toBe(0);
    });
});

describe('who is exempt', function (): void {
    it('counts a recurring taxable allowance toward the exemption', function (): void {
        $employee = ($this->hire)(['amount_cents' => 1_800_000]);

        $allowance = $this->actingAs($this->admin)->postJson('/api/v1/payroll/components', [
            'name' => 'Transport allowance',
            'kind' => 'earning',
            'basis' => 'fixed',
            'amount_cents' => 600_000,
            'schedule' => 'monthly_split',
            'taxable' => true,
        ])->assertCreated()->json('data');

        $this->actingAs($this->admin)->postJson('/api/v1/payroll/assignments', [
            'employee_id' => $employee['id'],
            'pay_component_id' => $allowance['id'],
            'effective_from' => '2026-01-01',
        ])->assertCreated();

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['withholding_tax_cents'])->toBe(12_120);
    });

    it('still exempts the basic alone', function (): void {
        $deductions = app(StatutoryDeductions::class);

        expect($deductions->isExempt(1_800_000))->toBeTrue()
            ->and($deductions->isExempt(1_800_000, 600_000))->toBeFalse();
    });
});

describe('one run per period', function (): void {
    it('refuses a second run for the same period', function (): void {
        ($this->hire)();

        ($this->open)()->assertCreated();

        ($this->open)()->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'already covers'));

        expect(PayRun::count())->toBe(1);
    });

    it('refuses a run overlapping one on a different calendar', function (): void {
        ($this->hire)();
        ($this->open)()->assertCreated();

        config(['cargo.payroll.runs_per_month' => 1]);

        ($this->open)(['period_start' => '2026-09-01', 'period_end' => '2026-09-30'])->assertStatus(422);
    });

    it('opens the period again once the draft is deleted', function (): void {
        ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');

        $this->actingAs($this->admin)->deleteJson("/api/v1/payroll/{$run['id']}")->assertNoContent();

        ($this->open)()->assertCreated();
    });

    it('lets only one of two duplicate drafts be approved', function (): void {
        ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');

        $original = PayRun::with('lines')->findOrFail($run['id']);
        $twin = $original->replicate(['reference']);
        $twin->save();

        foreach ($original->lines as $line) {
            $copy = $line->replicate();
            $copy->pay_run_id = $twin->getKey();
            $copy->save();
        }

        ($this->approve)($run['id'])->assertOk();
        ($this->approve)($twin->getKey())->assertStatus(422);
    });
});

describe('the store tab', function (): void {
    beforeEach(function (): void {
        $this->employee = ($this->hire)();

        $this->actingAs($this->admin)->postJson("/api/v1/employees/{$this->employee['id']}/store-credits", [
            'kind' => 'charge',
            'amount_cents' => 50_000,
            'description' => '3 kg rice',
            'charged_on' => '2026-09-05',
        ])->assertCreated();
    });

    it('splits Mart, advances and interest through this cutoff and collects only the remainder later', function (): void {
        $base = ['employee_id' => $this->employee['id'], 'payroll_scope' => 'office',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'apply_to_payroll' => true];
        $ca = CrewCutoffDeduction::create([...$base, 'kind' => 'cash_advance', 'amount_cents' => 12000]);
        $loan = CrewCutoffDeduction::create([...$base, 'kind' => 'loan', 'amount_cents' => 54000, 'loan_interest_cents' => 4000]);
        $future = CrewCutoffDeduction::create([...$base, 'kind' => 'loan', 'amount_cents' => 53000, 'loan_interest_cents' => 3000,
            'period_start' => '2026-09-16', 'period_end' => '2026-09-30']);
        $run = ($this->open)()->assertCreated()->assertJsonCount(2, 'data.lines.0.deduction_options.items')->json('data');
        $plan = ['mart_cents' => 15000, 'payments' => [
            ['id' => $ca->id, 'amount_cents' => 5000], ['id' => $loan->id, 'amount_cents' => 2000],
        ]];
        foreach ([[$future, 100], [$ca, 12001]] as [$row, $amount]) {
            ($this->adjust)($run, ['deduction_plan' => ['mart_cents' => 0,
                'payments' => [['id' => $row->id, 'amount_cents' => $amount]]]])->assertUnprocessable();
        }
        ($this->adjust)($run, ['deduction_plan' => [...$plan, 'mart_cents' => 50001]])->assertUnprocessable();
        ($this->adjust)($run, ['deduction_plan' => $plan])->assertOk()->assertJsonPath('data.lines.0.debt_carried_forward_cents', 59000);
        ($this->adjust)($run, ['deduction_plan' => null])->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 66000);
        ($this->adjust)($run, ['deduction_plan' => $plan])->assertOk();
        $id = $run['id'];
        $this->postJson("/api/v1/payroll/{$id}/rebuild")->assertOk()->assertJsonPath('data.lines.0.deduction_options.manual', true);
        $approved = ($this->approve)($id)->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 15000)
            ->assertJsonPath('data.lines.0.component_deductions_cents', 7000)->json('data');
        expect(collect($approved['lines'][0]['components'])->sum('loan_interest_cents'))->toBe(2000);
        ($this->adjust)($approved, ['deduction_plan' => null])->assertUnprocessable();
        $next = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])
            ->assertCreated()->assertJsonPath('data.lines.0.store_deduction_cents', 35000)
            ->assertJsonPath('data.lines.0.component_deductions_cents', 112000)->json('data.lines.0');
        expect(collect($next['components'])->sum('loan_interest_cents'))->toBe(5000);
    });

    it('requires another review if earlier collections change the interest split', function (): void {
        $loan = CrewCutoffDeduction::create(['employee_id' => $this->employee['id'], 'payroll_scope' => 'office',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'apply_to_payroll' => true,
            'kind' => 'loan', 'amount_cents' => 54000, 'loan_interest_cents' => 4000]);
        $first = ($this->open)()->assertCreated()->json('data');
        $next = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])->assertCreated()->json('data');
        $partial = ['deduction_plan' => ['mart_cents' => 0, 'payments' => [['id' => $loan->id, 'amount_cents' => 3000]]]];
        ($this->adjust)($first, $partial)->assertOk();
        ($this->adjust)($next, $partial)->assertOk();
        ($this->approve)($first['id'])->assertOk();
        ($this->approve)($next['id'])->assertConflict();
        ($this->adjust)($next, $partial)->assertOk();
        ($this->approve)($next['id'])->assertOk()->assertJsonPath('data.lines.0.components.0.loan_interest_cents', 1000);
    });

    it('rejects a manual Mart payment beyond the payroll limit', function (): void {
        $run = ($this->open)()->assertCreated()->json('data');
        ($this->adjust)($run, ['adjustments_cents' => 1000 - $run['lines'][0]['net_cents'] - 50000,
            'deduction_plan' => ['mart_cents' => 501, 'payments' => []]])->assertUnprocessable();
    });

    it('is not taken by two open drafts at once', function (): void {
        $first = ($this->open)()->assertCreated()->json('data.lines.0');
        $second = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])
            ->assertCreated()->json('data.lines.0');

        expect($first['store_deduction_cents'])->toBe(50_000)
            ->and($second['store_deduction_cents'])->toBe(0);
    });

    it('is re-capped at approval, and never driven below zero', function (): void {
        $run = ($this->open)()->assertCreated()->json('data');

        $this->actingAs($this->admin)->postJson("/api/v1/employees/{$this->employee['id']}/store-credits", [
            'kind' => 'payment',
            'amount_cents' => 30_000,
            'charged_on' => '2026-09-16',
        ])->assertCreated();

        $approved = ($this->approve)($run['id'])->assertOk()->json('data.lines.0');

        expect($approved['store_deduction_cents'])->toBe(20_000)
            ->and($approved['net_cents'])->toBe($approved['gross_cents'] - $approved['deductions_cents']);

        $balance = $this->actingAs($this->admin)
            ->getJson("/api/v1/employees/{$this->employee['id']}/store-credits")
            ->json('meta.balance_cents');

        expect($balance)->toBe(0);
    });

    it('does not take a later run’s repayment again for an earlier period', function (): void {
        $second = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])
            ->assertCreated()->json('data');
        ($this->approve)($second['id'])->assertOk();

        $first = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($first['store_deduction_cents'])->toBe(0)
            ->and((int) StoreCredit::where('kind', 'payment')->sum('amount_cents'))->toBe(50_000);
    });
});

it('allows staff to request before linking payroll and keeps their request private', function (): void {
    $user = User::factory()->create(['role' => 'dispatcher']);
    $oic = User::factory()->create(['role' => 'oic']);
    $url = '/api/v1/me/cash-advances';
    $id = $this->actingAs($user)->postJson($url, ['amount_cents' => 5000])->assertCreated()->json('data.id');
    $this->getJson($url)->assertOk()->assertJsonPath('data.mine.0.id', $id)->assertJsonCount(0, 'data.pending');
    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))->getJson($url)->assertOk()
        ->assertJsonCount(0, 'data.mine')->assertJsonCount(0, 'data.pending');
    $this->actingAs($oic)->postJson($url.'/'.$id.'/decision', ['status' => 'approved'])->assertNoContent();
    $this->actingAs($this->admin)->postJson('/api/v1/payroll/fund-requests/'.$id.'/disburse', [
        'from' => '2026-09-01', 'to' => '2026-09-15', 'payment_reference' => 'REF',
        'funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational',
    ])->assertUnprocessable();
    $this->assertDatabaseHas('payroll_fund_requests', ['id' => $id, 'status' => 'approved', 'deduction_id' => null]);
});

it('requires OIC approval before disbursing payroll funds once', function (string $kind, string $source, string $field, bool $viaPayroll = false): void {
    $employee = ($this->hireDriver)();
    $user = User::factory()->create(['role' => 'driver']);
    $employee->update(['user_id' => $user->id]);
    $oic = User::factory()->create(['role' => 'oic']);
    $mobile = '/api/v1/me/cash-advances';
    $office = '/api/v1/payroll/fund-requests';
    $details = ['amount_cents' => 10000, 'note' => 'Requested funds'];
    $this->actingAs($user)->getJson($mobile)->assertOk()->assertJsonCount(0, 'data.mine');
    $created = $kind === 'loan'
        ? $this->actingAs($this->admin)->postJson($office.'/employees/'.$employee->id, [...$details, 'kind' => 'loan', 'loan_term' => 2])
        : $this->postJson($mobile, $details);
    $id = $created->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $decision = $mobile.'/'.$id.'/decision';
    $pay = $office.'/'.$id.'/disburse';
    $treasury = User::factory()->create(['role' => 'treasury']);
    $releases = '/api/v1/finance/fund-releases';
    $release = $releases.'/'.$id.'/release';
    $advance = $kind === 'cash_advance';
    $category = $advance ? 'Cash Advance' : 'Crew Travel';
    $payment = ['from' => '2026-09-01', 'to' => '2026-09-15', 'payment_reference' => 'PAY-300',
        'funding_source' => $source, 'budget_subcategory' => $advance ? $category : 'Operational'];
    $this->actingAs($user)->postJson($decision, ['status' => 'approved'])->assertForbidden();
    $this->postJson($pay, $payment)->assertForbidden();
    $this->getJson($releases)->assertForbidden();
    $this->postJson($release, $payment)->assertForbidden();
    $this->actingAs($treasury)->getJson('/api/v1/navigation')->assertOk()->assertJsonFragment(['route' => '/treasury/fund-releases']);
    $this->getJson($releases)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($releases.'/periods?month=2026-09')->assertOk()->assertJsonPath('meta.month', '2026-09');
    $this->postJson($release, $payment)->assertConflict();
    $this->actingAs($this->admin)->postJson($pay, $payment)->assertConflict();
    $this->actingAs($oic)->getJson($mobile)->assertOk()->assertJsonPath('data.pending.0.id', $id);
    $this->getJson('/api/v1/finance/budget-requisitions/approvals?status=pending')->assertOk()
        ->assertJsonPath('meta.pending_payroll_requests.0.id', $id);
    $this->postJson($decision, ['status' => 'approved'])->assertNoContent();
    $this->postJson($decision, ['status' => 'declined'])->assertConflict();
    $this->actingAs($this->admin)->postJson($pay, $payment)->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    expect(CrewCutoffDeduction::where('employee_id', $employee->id)->count())->toBe(0);
    $opening = ['cash_on_hand_cents' => 30000, 'checking_balance_cents' => 40000, 'savings_balance_cents' => 50000, 'coop_balance_cents' => 20000];
    DB::table('company_cash_flow_accounts')->updateOrInsert(['company_id' => $user->company_id], [...$opening, $field => 9999]);
    $this->postJson($pay, $payment)->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $this->assertDatabaseMissing('company_cash_flow_movements', ['reference' => $id]);
    DB::table('company_cash_flow_accounts')->where('company_id', $user->company_id)->update($opening);
    $this->actingAs($treasury)->getJson($releases)->assertOk()->assertJsonPath('data.0.id', $id);
    if ($advance) {
        $this->getJson('/api/v1/finance/coop')->assertOk()->assertJsonPath('data.approved_cents', 10000)
            ->assertJsonPath('data.balance_cents', 20000)->assertJsonCount(0, 'data.entries');
    } else {
        $this->getJson('/api/v1/finance/budget-categories')->assertOk()->assertJsonPath("data.$source.0", 'Operational');
        $this->postJson('/api/v1/finance/budget-categories', ['source' => $source, 'name' => 'Crew Travel'])->assertOk();
    }
    DB::table('payroll_fund_requests')->where('id', $id)->update(['discord_resolved_at' => now()]);
    $payment['budget_subcategory'] = $category;
    $this->postJson($release, [...$payment, 'funding_source' => $source === 'checking' ? 'cash_on_hand' : 'checking'])
        ->assertJsonValidationErrors($advance ? 'funding_source' : 'budget_subcategory');
    $this->postJson($release, [...$payment, 'budget_subcategory' => 'Unknown'])->assertJsonValidationErrors('budget_subcategory');
    $this->postJson($release, [...$payment, 'funding_source' => null])->assertJsonValidationErrors('funding_source');
    $this->postJson($release, [...$payment, 'budget_subcategory' => null])->assertJsonValidationErrors('budget_subcategory');
    if ($source === 'savings' || $viaPayroll) {
        $this->actingAs($this->admin)->postJson($pay, $advance ? array_diff_key($payment, array_flip(['funding_source', 'budget_subcategory'])) : $payment)->assertNoContent();
        $this->actingAs($treasury);
    } else {
        $this->postJson($release, $payment)->assertNoContent();
    }
    $this->getJson($releases)->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->admin)->postJson($pay, $payment)->assertConflict();
    $this->assertDatabaseHas('company_cash_flow_accounts', ['company_id' => $user->company_id, ...$opening, $field => $opening[$field] - 10000]);
    $this->assertDatabaseHas('payroll_fund_requests', ['id' => $id, 'decided_by' => $oic->id, 'status' => 'disbursed', 'discord_resolved_at' => null, 'payment_reference' => 'PAY-300',
        'funding_source' => $source, 'budget_subcategory' => $category]);
    if ($advance) {
        $this->getJson('/api/v1/finance/coop')->assertOk()->assertJsonPath('data.approved_cents', 0)
            ->assertJsonPath('data.balance_cents', 10000)->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.reference', 'PAY-300')->assertJsonPath('data.entries.0.amount_cents', -10000);
    } else {
        $this->postJson('/api/v1/finance/budget-categories', ['source' => $source, 'previous' => 'Crew Travel', 'name' => 'Travel'])->assertOk();
    }
    $this->admin->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $this->getJson('/api/v1/shareholders/cash-flow/history?type=payables')->assertOk()
        ->assertJsonPath('data.entries.0.approver_name', $oic->name)
        ->assertJsonPath('data.entries.0.recorder_name', $source === 'savings' || $viaPayroll ? $this->admin->name : $treasury->name)
        ->assertJsonPath('data.entries.0.funding_source', $source)
        ->assertJsonPath('data.entries.0.budget_subcategory', $category);
    $records = '/api/v1/payroll/'.($kind === 'loan' ? 'loans' : 'cash-advances');
    $this->getJson($records.'?from=2026-09-01&to=2026-09-15')->assertOk()
        ->assertJsonPath('data.0.disbursement.funding_source', $source)
        ->assertJsonPath('data.0.disbursement.budget_subcategory', $category);
    if ($kind === 'loan') {
        $this->getJson($records.'?from=2026-09-16&to=2026-09-30')->assertOk()
            ->assertJsonPath('data.0.installment_number', 2)->assertJsonPath('data.0.disbursement', null);
    }
    expect(CrewCutoffDeduction::where('employee_id', $employee->id)->count())->toBe($kind === 'loan' ? 2 : 1);
})->with([
    ['cash_advance', 'coop', 'coop_balance_cents', false],
    ['loan', 'cash_on_hand', 'cash_on_hand_cents'],
    ['loan', 'checking', 'checking_balance_cents'],
    ['cash_advance', 'coop', 'coop_balance_cents', true],
    ['loan', 'savings', 'savings_balance_cents'],
]);

it('schedules exact loan installments across crew cutoffs and includes them in payroll', function (): void {
    $employee = ($this->hireDriver)();
    ($this->haul)('2026-09-05', $employee->driver_id);
    ($this->haul)('2026-09-20', $employee->driver_id);

    $draft = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $url = "/api/v1/payroll/crew-report/{$employee->id}/deductions";
    $loan = ['kind' => 'loan', 'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => 10_001, 'loan_term' => 3];

    $this->postJson($url, [...$loan, 'amount_cents' => 2])->assertUnprocessable()->assertJsonValidationErrors('loan_term');
    $this->postJson($url, $loan)->assertCreated()
        ->assertJsonPath('data.loan_term', 3)
        ->assertJsonPath('data.installment_number', 1)
        ->assertJsonPath('data.amount_cents', 3334);

    expect(CrewCutoffDeduction::query()->orderBy('period_end')->pluck('period_end')->all())
        ->toBe(['2026-09-15', '2026-09-30', '2026-10-15']);
    expect((int) CrewCutoffDeduction::query()->sum('amount_cents'))->toBe(10_001);

    $runUrl = "/api/v1/payroll/{$draft['id']}";
    $this->getJson($runUrl)->assertOk()
        ->assertJsonPath('data.lines.0.id', $draft['lines'][0]['id'])
        ->assertJsonPath('data.lines.0.net_cents', $draft['lines'][0]['net_cents'] - 3334)
        ->assertJsonFragment(['name' => 'Loan installment 1 of 3', 'amount_cents' => 3334]);
    $this->postJson($runUrl.'/rebuild')->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 3334);

    $second = ($this->open)(['scope' => 'crew', 'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
        ->assertCreated()->assertJsonFragment(['name' => 'Loan installment 2 of 3', 'amount_cents' => 3334])->json('data');
    ($this->approve)($second['id'])->assertOk();
    $this->postJson($url, $loan)->assertUnprocessable();
    $this->getJson($runUrl)->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 3334);
    $this->getJson('/api/v1/payroll/crew-report/deductions?from=2026-10-01&to=2026-10-15')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.installment_number', 3)
        ->assertJsonPath('data.0.amount_cents', 3333);
    expect(CrewCutoffDeduction::query()->count())->toBe(3);
});

it('uses saved declining-balance rates and applies new crew advances when enabled', function (): void {
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $employee = ($this->hireDriver)();
    ($this->haul)('2026-09-05', $employee->driver_id);
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $runUrl = '/api/v1/payroll/'.$run['id'];
    $settingsUrl = '/api/v1/automation/payroll-deduction-settings';
    $cutoff = ['from' => '2026-09-01', 'to' => '2026-09-15'];
    $advanceUrl = "/api/v1/payroll/cash-advances/{$employee->id}";
    $this->postJson($advanceUrl, [...$cutoff, 'amount_cents' => 2000])->assertCreated()->assertJsonPath('data.apply_to_payroll', false);
    $settings = [
        'loan_max_cutoffs' => 4, 'loan_max_amount_cents' => 1_000_000,
        'loan_rates' => [['term' => 4, 'rate_bp' => 200]],
        'cash_advance_max_amount_cents' => 20_000, 'apply_crew_cash_advances' => true,
    ];
    $this->putJson($settingsUrl, $settings)->assertForbidden();
    $this->admin->forceFill(['developer_access' => true])->save();
    $this->putJson($settingsUrl, [...$settings, 'loan_max_cutoffs' => 3])->assertUnprocessable()->assertJsonValidationErrors('loan_rates');
    $this->putJson($settingsUrl, $settings)->assertOk()->assertJsonPath('data.loan_rates.0.rate_bp', 200);
    $this->getJson('/api/v1/payroll/deduction-settings')->assertOk()->assertJsonPath('data.apply_crew_cash_advances', true);

    $loan = [...$cutoff, 'kind' => 'loan', 'amount_cents' => 200_000, 'loan_term' => 4];
    $loanUrl = "/api/v1/payroll/crew-report/{$employee->id}/deductions";
    $this->postJson($loanUrl, [...$loan, 'expected_rate_bp' => 100])->assertConflict();
    $this->postJson($loanUrl, [...$loan, 'loan_term' => 5])->assertUnprocessable()->assertJsonValidationErrors('loan_term');
    $this->postJson($loanUrl, [...$loan, 'expected_rate_bp' => 200])->assertCreated()
        ->assertJsonPath('data.loan_interest_cents', 4000)->assertJsonPath('data.amount_cents', 54000);
    expect(CrewCutoffDeduction::query()->where('kind', 'loan')->orderBy('installment_number')->pluck('amount_cents')->all())
        ->toBe([54_000, 53_000, 52_000, 51_000]);

    $this->postJson($advanceUrl, [...$cutoff, 'amount_cents' => 20_001])->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $this->postJson($advanceUrl, [...$cutoff, 'amount_cents' => 5000])->assertCreated()->assertJsonPath('data.apply_to_payroll', true);
    $this->getJson($runUrl)->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 59_000);

    $this->putJson($settingsUrl, [...$settings, 'loan_rates' => [], 'apply_crew_cash_advances' => false])->assertOk();
    $this->postJson($runUrl.'/rebuild')->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 59_000);
    ($this->approve)($run['id'])->assertOk();
    ($this->pay)($run['id'])->assertOk();
    $entry = PayRun::query()->findOrFail($run['id'])->journalEntry;
    expect($entry->lines()->where('memo', 'Employee loan interest')->sole()->credit_cents)->toBe(4000);
});

it('keeps a Mart balance outstanding when an office employee has no pay for the cutoff', function (): void {
    $employee = ($this->hire)(['amount_cents' => 0]);
    $this->company->forceFill(['payroll_deduction_settings' => ['mart_loan_term' => 2]])->saveOrFail();
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee['id'];
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 2000, 'charged_on' => '2026-09-10'])
        ->assertCreated();

    $run = ($this->open)()->assertCreated()
        ->assertJsonPath('data.lines.0.net_cents', 0)
        ->assertJsonPath('data.lines.0.mart_pending_transfer_cents', 0)
        ->json('data');
    ($this->approve)($run['id'])->assertOk()
        ->assertJsonPath('data.lines.0.mart_transferred_cents', 0);
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 2000);
    expect(MartLoanTransition::query()->count())->toBe(0);
});

it('transfers the whole office Mart balance above the combined cap and records later repayment', function (): void {
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $employee = ($this->hire)();
    $this->admin->forceFill(['developer_access' => true])->saveOrFail();
    $this->putJson('/api/v1/automation/payroll-deduction-settings', [
        'loan_max_cutoffs' => 12, 'loan_max_amount_cents' => 1_000_000,
        'cash_advance_max_amount_cents' => 1_000_000, 'apply_crew_cash_advances' => false,
        'mart_loan_term' => 2,
        'loan_rates' => [['term' => 2, 'rate_bp' => 200]],
    ])->assertOk()->assertJsonPath('data.mart_loan_term', 2);

    $run = ($this->open)()->assertCreated()->json('data');
    $runUrl = '/api/v1/payroll/'.$run['id'];
    $cutoff = ['from' => '2026-09-01', 'to' => '2026-09-15'];
    $advance = 50_000;
    $limit = intdiv($run['lines'][0]['net_cents'], 2);
    $balance = $limit - $advance + 1;
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee['id'];
    $this->postJson('/api/v1/payroll/cash-advances/'.$employee['id'], [...$cutoff, 'amount_cents' => $advance])->assertCreated();
    $charge = ['kind' => 'charge', 'charged_on' => '2026-09-10'];
    $this->postJson($ledger, [...$charge, 'amount_cents' => $balance - 1])->assertCreated();
    $this->postJson($runUrl.'/refresh-store-deductions')->assertOk()
        ->assertJsonPath('data.lines.0.store_deduction_cents', $balance - 1)
        ->assertJsonPath('data.lines.0.mart_pending_transfer_cents', 0);
    $this->postJson($ledger, [...$charge, 'amount_cents' => 1])->assertCreated();
    $this->postJson($runUrl.'/refresh-store-deductions')->assertOk()
        ->assertJsonPath('data.lines.0.store_deduction_cents', 0)
        ->assertJsonPath('data.lines.0.mart_pending_transfer_cents', $balance);
    expect(MartLoanTransition::query()->count())->toBe(0);

    $next = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
        ->assertCreated()->json('data');
    ($this->approve)($run['id'])->assertOk()
        ->assertJsonPath('data.lines.0.store_deduction_cents', 0)
        ->assertJsonPath('data.lines.0.mart_transferred_cents', $balance)
        ->assertJsonPath('data.lines.0.net_cents', $run['lines'][0]['net_cents'] - $advance);
    ($this->approve)($run['id'])->assertUnprocessable();

    $transition = MartLoanTransition::query()->sole();
    $installments = $transition->installments()->get();
    expect($installments->pluck('period_end')->all())->toBe(['2026-09-30', '2026-10-15'])
        ->and($installments->sum('amount_cents') - $installments->sum('loan_interest_cents'))->toBe($balance)
        ->and($installments->first()->loan_interest_cents)->toBe(intdiv($balance * 200 + 5000, 10000));
    $entry = StoreCredit::query()->where('kind', 'loan_transfer')->sole();
    $this->deleteJson('/api/v1/payroll/store-credits/'.$entry->id)->assertUnprocessable();

    $this->getJson('/api/v1/payroll/loans?from=2026-09-16&to=2026-09-30')->assertOk()
        ->assertJsonPath('data.0.mart_loan_transition_id', $transition->id);
    $this->getJson('/api/v1/payroll/'.$next['id'])->assertOk()
        ->assertJsonPath('data.lines.0.component_deductions_cents', $installments->first()->amount_cents)
        ->assertJsonPath('data.lines.0.store_deduction_cents', 0);
    ($this->approve)($next['id'])->assertOk();
    ($this->pay)($next['id'])->assertOk();
    $this->getJson($ledger)->assertOk()
        ->assertJsonPath('meta.balance_cents', 0)
        ->assertJsonPath('meta.mart_loan_transitions.0.principal_cents', $balance)
        ->assertJsonPath('meta.mart_loan_transitions.0.loan_rate_bp', 200)
        ->assertJsonPath('meta.debt_transactions.1.payroll_status', 'paid');
});

it('carries excess crew cash advances forward and transfers Mart Utang when the combined debt exceeds the cap', function (): void {
    $employee = ($this->hireDriver)();
    $this->company->forceFill(['payroll_deduction_settings' => ['mart_loan_term' => 2]])->saveOrFail();
    ($this->haul)('2026-09-05', $employee->driver_id);
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $limit = intdiv($run['lines'][0]['net_cents'], 2);
    $this->postJson('/api/v1/payroll/cash-advances/'.$employee->id, [
        'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => $limit + 1,
    ])->assertCreated()->assertJsonPath('data.apply_to_payroll', true);
    $this->postJson('/api/v1/payroll/store-credits/employees/'.$employee->id, [
        'kind' => 'charge', 'amount_cents' => 2000, 'charged_on' => '2026-09-05',
    ])->assertCreated();

    ($this->approve)($run['id'])->assertOk()
        ->assertJsonPath('data.lines.0.component_deductions_cents', $limit)
        ->assertJsonPath('data.lines.0.debt_carried_forward_cents', 1)
        ->assertJsonPath('data.lines.0.mart_transferred_cents', 2000)
        ->assertJsonPath('data.lines.0.store_deduction_cents', 0);
    $this->getJson('/api/v1/payroll/store-credits/employees/'.$employee->id)->assertOk()
        ->assertJsonPath('meta.balance_cents', 0);
});

it('deducts an overdue loan up to half of take-home pay each cutoff and stops when repaid', function (): void {
    $employee = ($this->hireDriver)();
    ($this->haul)('2026-09-05', $employee->driver_id);
    ($this->haul)('2026-09-20', $employee->driver_id);
    ($this->haul)('2026-10-05', $employee->driver_id);
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $limit = intdiv($run['lines'][0]['net_cents'], 2);
    $principal = $limit + 20_000;
    $loan = $this->postJson('/api/v1/payroll/crew-report/'.$employee->id.'/deductions', [
        'kind' => 'loan', 'amount_cents' => $principal, 'loan_term' => 1,
        'from' => '2026-09-01', 'to' => '2026-09-15',
    ])->assertCreated()->json('data.id');

    $runUrl = '/api/v1/payroll/'.$run['id'];
    $this->getJson($runUrl)->assertOk()
        ->assertJsonPath('data.lines.0.component_deductions_cents', $limit)
        ->assertJsonPath('data.lines.0.debt_carried_forward_cents', 20_000);
    $this->postJson($runUrl.'/rebuild')->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', $limit);
    ($this->approve)($run['id'])->assertOk()->assertJsonPath('data.lines.0.debt_carried_forward_cents', 20_000);

    $next = ($this->open)(['scope' => 'crew', 'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
        ->assertCreated()->json('data');
    expect($next['lines'][0]['component_deductions_cents'])->toBe(20_000);
    ($this->approve)($next['id'])->assertOk()->assertJsonPath('data.lines.0.debt_carried_forward_cents', 0);

    ($this->open)(['scope' => 'crew', 'period_start' => '2026-10-01', 'period_end' => '2026-10-15', 'pay_date' => '2026-10-15'])
        ->assertCreated()->assertJsonPath('data.lines.0.component_deductions_cents', 0);
    expect(CrewCutoffDeduction::findOrFail($loan)->payrollComponents()->sum('amount_cents'))->toEqual($principal);
});

it('leaves historically collected loans settled when the old payslips have no deduction link', function (): void {
    $employee = ($this->hireDriver)();
    ($this->haul)('2026-09-05', $employee->driver_id);
    ($this->haul)('2026-09-20', $employee->driver_id);
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $loan = $this->postJson('/api/v1/payroll/crew-report/'.$employee->id.'/deductions', [
        'kind' => 'loan', 'amount_cents' => 20_000, 'loan_term' => 1,
        'from' => '2026-09-01', 'to' => '2026-09-15',
    ])->assertCreated()->json('data.id');
    ($this->approve)($run['id'])->assertOk()->assertJsonPath('data.lines.0.component_deductions_cents', 20_000);
    CrewCutoffDeduction::findOrFail($loan)->payrollComponents()->update(['crew_cutoff_deduction_id' => null]);

    ($this->open)(['scope' => 'crew', 'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
        ->assertCreated()->assertJsonPath('data.lines.0.component_deductions_cents', 0);
});

it('groups earlier trips by cutoff and keeps the signed-in driver’s own trip pay', function (): void {
    $employee = ($this->hireDriver)();
    $user = User::factory()->create(['role' => 'driver']);
    $employee->driver->update(['user_id' => $user->id]);
    $employee->update(['user_id' => $user->id]);
    $first = ($this->haul)('2026-09-15', $employee->driver_id);
    $latest = ($this->haul)('2026-09-16', $employee->driver_id);
    $latest->update(['start_odometer_km' => 9876]);
    ($this->haul)('2026-09-17', Driver::whereKeyNot($employee->driver_id)->firstOrFail()->id);

    $this->actingAs($user)->getJson('/api/v1/me/trip-cutoffs?month=2026-09')->assertOk()
        ->assertJsonCount(2, 'data.cutoffs')->assertJsonCount(1, 'data.cutoffs.0.trips')
        ->assertJsonPath('data.cutoffs.0.trips.0.id', $latest->id)
        ->assertJsonPath('data.cutoffs.0.trips.0.start_odometer_km', 9876)
        ->assertJsonPath('data.cutoffs.0.trips.0.pay_cents', 150000)
        ->assertJsonPath('data.cutoffs.1.trips.0.id', $first->id)
        ->assertJsonPath('data.cutoffs.1.trips.0.assignment_role', 'driver')
        ->assertJsonMissingPath('data.store');
});

it('gives a driver only their own approved cutoff pay, trips, loan records, and store activity', function (): void {
    $employee = ($this->hireDriver)();
    $driver = User::where('email', 'marco@cargorush.ph')->firstOrFail();
    $employee->update(['user_id' => $driver->id]);
    $trip = ($this->haul)('2026-09-05', $employee->driver_id);
    ($this->haul)('2026-09-06', Driver::whereKeyNot($employee->driver_id)->firstOrFail()->id);
    $other = ($this->hire)();

    foreach ([$employee->id => 50025, $other['id'] => 75000] as $employeeId => $amount) {
        StoreCredit::create([
            'employee_id' => $employeeId,
            'kind' => 'charge',
            'amount_cents' => $amount,
            'charged_on' => '2026-09-05',
        ]);
        CrewCutoffDeduction::create([
            'employee_id' => $employeeId,
            'kind' => 'loan',
            'amount_cents' => $amount,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-15',
        ]);
    }

    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $url = '/api/v1/me/driver-pay?month=2026-09&employee_id='.$other['id'];
    $this->actingAs($this->admin)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_access_payroll', false);
    $this->getJson($url)->assertForbidden();
    $this->actingAs($driver)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.has_fleet_trips', true)
        ->assertJsonPath('data.can_access_payroll', true);
    $this->actingAs($driver)->getJson($url)->assertOk()->assertJsonCount(0, 'data.payslips');
    $approved = ($this->approve)($run['id'])->assertOk()->json('data.lines.0');

    $response = $this->actingAs($driver)->getJson($url)->assertOk()
        ->assertJsonCount(1, 'data.payslips')
        ->assertJsonPath('data.payslips.0.net_cents', $approved['net_cents'])
        ->assertJsonFragment(['label' => 'Store credit', 'amount_cents' => 50025])
        ->assertJsonCount(1, 'data.loans')
        ->assertJsonPath('data.loans.0.amount_cents', 50025)
        ->assertJsonPath('data.store.balance_cents', 0)
        ->assertJsonCount(2, 'data.store.entries')
        ->assertJsonPath('data.store.entries.0.from_payroll', true)
        ->assertJsonPath('data.store.entries.0.signed_cents', -50025);

    expect(collect($response->json('data.cutoffs'))->pluck('trips')->flatten(1)->pluck('id')->all())->toBe([$trip->id]);
});

it('shows the account name and primary HR position independently of login role and additional jobs', function (): void {
    $staff = User::factory()->create(['role' => 'dispatcher']);
    $employee = ($this->hire)();
    Employee::findOrFail($employee['id'])->update([
        'user_id' => $staff->id,
        'position_id' => Position::where('key', 'mechanic')->sole()->id,
        'additional_position_ids' => [Position::where('key', 'accountant')->sole()->id],
    ]);

    $this->actingAs($staff)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.name', $staff->name)
        ->assertJsonPath('data.primary_position', 'Mechanic')
        ->assertJsonPath('data.is_active_employee', true)
        ->assertJsonPath('data.role', 'dispatcher');
});

it('gives helpers and office staff their own payroll without trip records', function (): void {
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $helper = User::factory()->create(['role' => 'driver']);
    $record = Driver::create(['user_id' => $helper->id, 'name' => $helper->name, 'role' => 'helper']);
    $staff = User::factory()->create(['role' => 'dispatcher']);
    $helperEmployee = ($this->hire)(['position' => 'Helper', 'first_name' => 'Jamie']);
    $staffEmployee = ($this->hire)();

    Employee::findOrFail($helperEmployee['id'])->update(['user_id' => $helper->id, 'driver_id' => $record->id]);
    Employee::findOrFail($staffEmployee['id'])->update(['user_id' => $staff->id]);

    foreach ([$helperEmployee['id'] => 10000, $staffEmployee['id'] => 25000] as $employeeId => $amount) {
        CrewCutoffDeduction::create([
            'employee_id' => $employeeId,
            'kind' => 'loan',
            'amount_cents' => $amount,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-15',
        ]);
    }

    foreach (['crew', 'office'] as $scope) {
        $run = ($this->open)(['scope' => $scope])->assertCreated()->json('data');
        ($this->approve)($run['id'])->assertOk();
        ($this->pay)($run['id'])->assertOk();
    }

    foreach ([[$helper, $staffEmployee['id'], 10000], [$staff, $helperEmployee['id'], 25000]] as [$user, $otherId, $amount]) {
        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'Payroll test handset',
        ])->assertCreated()->assertJsonPath('data.has_fleet_trips', false)->assertJsonPath('data.can_access_payroll', true);
        $this->actingAs($user)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.primary_position', $user->is($helper) ? 'Helper' : 'Office Staff')
            ->assertJsonPath('data.has_fleet_trips', false)
            ->assertJsonPath('data.can_access_payroll', true);
        $this->actingAs($user)->getJson('/api/v1/me/driver-pay?month=2026-09&employee_id='.$otherId)
            ->assertOk()
            ->assertJsonCount(0, 'data.cutoffs')
            ->assertJsonCount(1, 'data.payslips')
            ->assertJsonPath('data.payslips.0.status', 'paid')
            ->assertJsonCount(1, 'data.loans')
            ->assertJsonPath('data.loans.0.amount_cents', $amount);
    }
});

it('keeps trips available for a driver without payroll and recognizes a legacy payroll link', function (): void {
    $driver = User::where('email', 'marco@cargorush.ph')->firstOrFail();
    $this->actingAs($driver)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.primary_position', null)
        ->assertJsonPath('data.is_active_employee', false)
        ->assertJsonPath('data.has_fleet_trips', true)
        ->assertJsonPath('data.can_access_payroll', false);
    $this->getJson('/api/v1/me/driver-pay')->assertNotFound();

    $this->actingAs($this->admin);
    $employee = ($this->hireDriver)();
    $employee->update(['user_id' => null, 'driver_id' => $driver->driver->id]);

    $this->actingAs($driver)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.primary_position', 'Driver')
        ->assertJsonPath('data.can_access_payroll', true);
    $this->getJson('/api/v1/me/driver-pay')->assertOk();
});

it('links the existing administrator login to their own payroll and eMart record', function (): void {
    $this->admin->forceFill(['portal_access' => ['coop' => true]])->save();
    $wrongEmployee = ($this->hire)(['email' => 'other@example.test']);
    $employee = ($this->hire)(['email' => $this->admin->email]);
    $url = '/api/v1/employees/'.$employee['id'].'/admin-login';
    $adminId = $this->admin->id;

    $this->actingAs(User::factory()->create(['role' => 'driver']))->postJson($url)->assertForbidden();
    $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$wrongEmployee['id'].'/admin-login')
        ->assertUnprocessable();

    $this->postJson($url)->assertOk()->assertJsonPath('data.user_id', $adminId);
    $this->postJson($url)->assertOk()->assertJsonPath('data.user_id', $adminId);
    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.id', $adminId)
        ->assertJsonPath('data.role', 'administrator')
        ->assertJsonPath('data.can_access_payroll', true)
        ->assertJsonPath('data.can_access_emart', true);
    $this->getJson('/api/v1/me/driver-pay')->assertOk();
    $this->getJson('/api/v1/me/emart')->assertOk();

    $duplicate = ($this->hire)(['email' => $this->admin->email]);
    $this->postJson('/api/v1/employees/'.$duplicate['id'].'/admin-login')->assertUnprocessable();
});

it('lets the mobile administrator link exactly one employee with their sign-in email', function (): void {
    $url = '/api/v1/me/employee-link';
    $this->actingAs(User::factory()->create(['role' => 'driver']))->postJson($url)->assertForbidden();
    $this->actingAs($this->admin)->postJson($url)->assertUnprocessable();

    $employee = ($this->hire)(['email' => strtoupper($this->admin->email)]);
    $duplicate = ($this->hire)(['email' => $this->admin->email]);
    $this->postJson($url)->assertUnprocessable();
    expect(Employee::findOrFail($employee['id'])->user_id)->toBeNull();

    Employee::findOrFail($duplicate['id'])->update(['email' => 'different@example.test']);
    $this->postJson($url)->assertOk()
        ->assertJsonPath('data.id', $this->admin->id)
        ->assertJsonPath('data.role', 'administrator')
        ->assertJsonPath('data.can_access_payroll', true)
        ->assertJsonPath('data.can_access_emart', false);
    expect(Employee::findOrFail($employee['id'])->user_id)->toBe($this->admin->id);
    $this->postJson($url)->assertOk()->assertJsonPath('data.can_access_payroll', true);
});

describe('a payslip never pays less than nothing', function (): void {
    it('refuses an adjustment that leaves the net negative, and saves nothing', function (): void {
        ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');

        ($this->adjust)($run, ['other_deductions_cents' => 2_000_000])->assertStatus(422);

        $line = PayRun::with('lines')->findOrFail($run['id'])->lines->first();

        expect($line->other_deductions_cents)->toBe(0)
            ->and($line->net_cents)->toBe(1_327_130);
    });

    it('lets the store deduction give way first', function (): void {
        $employee = ($this->hire)();
        $this->actingAs($this->admin)->postJson("/api/v1/employees/{$employee['id']}/store-credits", [
            'kind' => 'charge', 'amount_cents' => 50_000, 'charged_on' => '2026-09-05',
        ])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');

        $line = ($this->adjust)($run, ['other_deductions_cents' => 1_300_000])->assertOk()->json('data.lines.0');

        expect($line['store_deduction_cents'])->toBe(13_565)
            ->and($line['net_cents'])->toBe(13_565);

        $line = ($this->adjust)($run, ['other_deductions_cents' => 0])->assertOk()->json('data.lines.0');

        expect($line['store_deduction_cents'])->toBe(50_000);
    });

    it('refuses a hand-added deduction the payslip cannot bear', function (): void {
        ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/lines/{$run['lines'][0]['id']}/deductions", [
                'name' => 'Breakage', 'amount_cents' => 2_000_000,
            ])->assertStatus(422);

        expect(PayRun::with('lines.components')->findOrFail($run['id'])->lines->first()->components)->toBeEmpty();
    });
});

describe('every trip paid exactly once', function (): void {
    beforeEach(function (): void {
        $this->driver = ($this->hireDriver)();

        $office = $this->open;
        $this->open = fn (array $overrides = []) => $office(['scope' => 'crew', ...$overrides]);
    });

    it('pays a back-dated trip on the next run, and nothing twice', function (): void {
        ($this->haul)('2026-09-05', $this->driver->driver_id);

        $first = ($this->open)()->assertCreated()->json('data');
        expect($first['lines'][0]['trips'])->toBe(1);
        ($this->approve)($first['id'])->assertOk();

        ($this->haul)('2026-09-10', $this->driver->driver_id);
        ($this->haul)('2026-09-20', $this->driver->driver_id);

        $second = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])
            ->assertCreated()->json('data');

        expect($second['lines'][0]['trips'])->toBe(2)
            ->and($second['lines'][0]['basic_cents'])->toBe(300_000);

        ($this->approve)($second['id'])->assertOk();

        $third = ($this->open)(['period_start' => '2026-10-01', 'period_end' => '2026-10-15'])
            ->assertCreated()->json('data');

        expect($third['lines'][0]['trips'])->toBe(0);

        expect(PayRunLineTrip::query()->settled()->count())->toBe(3);
    });

    it('refuses to approve a second draft carrying a trip the first has paid', function (): void {
        ($this->haul)('2026-09-05', $this->driver->driver_id);
        $first = ($this->open)()->assertCreated()->json('data');
        ($this->approve)($first['id'])->assertOk();

        ($this->haul)('2026-09-10', $this->driver->driver_id);

        $second = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30'])
            ->assertCreated()->json('data');
        $third = ($this->open)(['period_start' => '2026-10-01', 'period_end' => '2026-10-15'])
            ->assertCreated()->json('data');

        expect($second['lines'][0]['trips'])->toBe(1)
            ->and($third['lines'][0]['trips'])->toBe(1);

        ($this->approve)($second['id'])->assertOk();
        ($this->approve)($third['id'])->assertStatus(422);

        $rebuilt = $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$third['id']}/rebuild")
            ->assertOk()->json('data');

        expect($rebuilt['lines'][0]['trips'])->toBe(0);
        ($this->approve)($third['id'])->assertOk();
    });
});

describe('where the wages post', function (): void {
    it('posts crew wages to cost of services and the office to 5200, balanced', function (): void {
        $this->fundCashFlow(cashOnHand: 5_000_000);
        $driver = ($this->hireDriver)();
        ($this->hire)();
        ($this->haul)('2026-09-05', $driver->driver_id);

        $journal = function (array $run): Collection {
            ($this->approve)($run['id'])->assertOk();
            $paid = ($this->pay)($run['id'])->assertOk()->json('data');

            return collect(
                $this->actingAs($this->admin)
                    ->getJson("/api/v1/accounting/journal/{$paid['journal_entry_id']}")
                    ->json('data.lines')
            );
        };

        $crew = $journal(($this->open)(['scope' => 'crew'])->assertCreated()->json('data'));
        $office = $journal(($this->open)()->assertCreated()->json('data'));

        $notEmployer = fn (array $line): bool => str_contains((string) $line['memo'], 'employer share');

        expect($crew->reject($notEmployer)->where('account_code', '5020')->sum('debit_cents'))->toBe(150_000)
            ->and($crew->where('account_code', '5200')->sum('debit_cents'))->toBe(0)
            ->and($crew->where('account_code', '5020')->sum('debit_cents'))->toBe(150_000 + 41_000)
            ->and($crew->sum('debit_cents'))->toBe($crew->sum('credit_cents'));

        expect($office->reject($notEmployer)->where('account_code', '5200')->sum('debit_cents'))->toBe(1_500_000)
            ->and($office->where('account_code', '5020')->sum('debit_cents'))->toBe(0)
            ->and($office->where('account_code', '5200')->sum('debit_cents'))->toBe(1_500_000 + 199_000)
            ->and($office->sum('debit_cents'))->toBe($office->sum('credit_cents'));
    });
});

it('routes unpaid advances and posted Mart charges through today to Loans before approval', function (): void {
    $this->travelTo(now()->parse('2026-09-21'));
    $this->company->forceFill(['payroll_deduction_settings' => ['crew_loan_term' => 3]])->saveOrFail();
    $employee = ($this->hireDriver)();
    $employee->update(['sss_enrolled' => false, 'philhealth_enrolled' => false, 'pagibig_enrolled' => false, 'withholding_tax_enabled' => false]);
    ($this->haul)('2026-09-05', $employee->driver_id)->forceFill(['driver_salary_cents' => 100_000])->save();
    $run = ($this->open)(['scope' => 'crew', 'pay_date' => '2026-09-20'])->assertCreated()->json('data');
    $this->postJson('/api/v1/payroll/cash-advances/'.$employee->id, [
        'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => 500_000,
    ])->assertCreated();
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee->id;
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 30_000, 'charged_on' => '2026-09-20'])->assertCreated();
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 10_000, 'charged_on' => '2026-09-21'])->assertCreated();
    $url = '/api/v1/payroll/'.$run['id'].'/lines/'.$run['lines'][0]['id'].'/loan-request';
    $this->postJson($url)->assertOk()->assertJsonPath('data.lines.0.net_cents', 50_000);
    $this->postJson($url)->assertConflict();
    $this->getJson('/api/v1/payroll/loans/requests')->assertJsonPath('data.0.principal_cents', 490_000);
    ($this->approve)($run['id'])->assertUnprocessable();
    $this->postJson($url, ['term' => 2, 'principal_cents' => 450_000])->assertConflict();
    $this->postJson($url, ['term' => 2, 'principal_cents' => 490_000])->assertOk()
        ->assertJsonPath('data.lines.0.crew_loan.total_cents', 519_400);
    $this->getJson('/api/v1/payroll/loans/requests')->assertJsonPath('data.0.status', 'issued')
        ->assertJsonCount(2, 'data.0.installments')->assertJsonPath('data.0.installments.0.remaining_cents', 259_700);
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 0);
    $this->getJson('/api/v1/payroll/cash-advances?from=2026-09-01&to=2026-09-15')
        ->assertJsonPath('data.0.converted_cents', 450_000)
        ->assertJsonPath('data.0.committed_cents', 50_000);
    $this->postJson($url, ['term' => 2, 'principal_cents' => 490_000])->assertConflict();
    $this->postJson('/api/v1/payroll/'.$run['id'].'/refresh-store-deductions')->assertOk()->assertJsonPath('data.lines.0.net_cents', 50_000);
    $this->postJson('/api/v1/payroll/'.$run['id'].'/rebuild')->assertOk()->assertJsonPath('data.lines.0.net_cents', 50_000);
    ($this->approve)($run['id'])->assertOk();
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 0);
    expect(CrewCutoffDeduction::whereNotNull('source_line_id')->count())->toBe(2);
});

it('keeps manually deferred crew debts on the original balances instead of issuing a new loan', function (string $setting): void {
    $this->company->forceFill(['payroll_deduction_settings' => [$setting => 3]])->saveOrFail();
    $employee = ($this->hireDriver)();
    ($this->haul)('2026-09-05', $employee->driver_id)->forceFill(['driver_salary_cents' => 1_000_000])->save();
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $advance = $this->postJson('/api/v1/payroll/cash-advances/'.$employee->id, [
        'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => 600_000,
    ])->assertCreated()->json('data.id');
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee->id;
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 600_000, 'charged_on' => '2026-09-05'])->assertCreated();
    ($this->adjust)($run, ['deduction_plan' => ['mart_cents' => 100_000,
        'payments' => [['id' => $advance, 'amount_cents' => 120_000]]]])->assertOk()
        ->assertJsonPath('data.lines.0.crew_loan', null)->assertJsonPath('data.lines.0.mart_pending_transfer_cents', 0)
        ->assertJsonPath('data.lines.0.components.0.debt_kind', 'cash_advance');
    ($this->approve)($run['id'])->assertOk()->assertJsonPath('data.lines.0.debt_carried_forward_cents', 480_000)
        ->assertJsonPath('data.lines.0.store_deduction_cents', 100_000);
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 500_000);
    expect(MartLoanTransition::count())->toBe(0)->and(CrewCutoffDeduction::count())->toBe(1);
})->with(['crew_loan_term', 'mart_loan_term']);

it('caps combined crew debt, transfers only the remainder and collects the flat schedule once', function (): void {
    $this->company->forceFill(['payroll_deduction_settings' => ['crew_loan_term' => 3]])->saveOrFail();
    $employee = ($this->hireDriver)();
    $employee->update(['sss_enrolled' => false, 'philhealth_enrolled' => false, 'pagibig_enrolled' => false, 'withholding_tax_enabled' => false]);
    ($this->haul)('2026-09-05', $employee->driver_id)->forceFill(['driver_salary_cents' => 1_000_000])->save();
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    $advance = $this->postJson('/api/v1/payroll/cash-advances/'.$employee->id, [
        'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => 600_000,
    ])->assertCreated()->assertJsonPath('data.apply_to_payroll', true)->json('data.id');
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee->id;
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 600_000, 'charged_on' => '2026-09-05'])->assertCreated();
    ($this->approve)($run['id'])->assertConflict();
    $refresh = '/api/v1/payroll/'.$run['id'].'/refresh-store-deductions';
    $this->postJson($refresh)->assertOk()->assertJsonPath('data.lines.0.net_cents', 500_000)
        ->assertJsonPath('data.lines.0.crew_loan.principal_cents', 700_000)
        ->assertJsonPath('data.lines.0.crew_loan.interest_cents', 63_000);
    expect(CrewCutoffDeduction::whereNotNull('source_line_id')->count())->toBe(0);
    ($this->approve)($run['id'])->assertOk()->assertJsonPath('data.lines.0.debt_carried_forward_cents', 0);
    ($this->approve)($run['id'])->assertUnprocessable();
    $schedule = CrewCutoffDeduction::whereNotNull('source_line_id')->orderBy('installment_number')->get();
    expect($schedule->pluck('amount_cents')->all())->toBe([254_333, 254_333, 254_334])
        ->and($schedule->sum('loan_interest_cents'))->toBe(63_000)
        ->and(CrewCutoffDeduction::find($advance)->converted_cents)->toBe(100_000);
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 0);
    foreach ($schedule as $payment) {
        ($this->haul)($payment->period_start, $employee->driver_id)->forceFill(['driver_salary_cents' => 1_000_000])->save();
        $next = ($this->open)(['scope' => 'crew', 'period_start' => $payment->period_start, 'period_end' => $payment->period_end, 'pay_date' => $payment->period_end])
            ->assertCreated()->assertJsonPath('data.lines.0.component_deductions_cents', $payment->amount_cents)->json('data');
        ($this->approve)($next['id'])->assertOk()->assertJsonPath('data.lines.0.crew_loan', null);
    }
});

it('uses the remaining half-pay room for Mart and leaves zero earnings unconverted', function (): void {
    $this->actingAs($this->admin);
    $this->company->forceFill(['payroll_deduction_settings' => ['crew_loan_term' => 3]])->saveOrFail();
    $employee = ($this->hireDriver)();
    $ledger = '/api/v1/payroll/store-credits/employees/'.$employee->id;
    $this->postJson($ledger, ['kind' => 'charge', 'amount_cents' => 200_000, 'charged_on' => '2026-09-05'])->assertCreated();
    $run = ($this->open)(['scope' => 'crew'])->assertCreated()->assertJsonPath('data.lines.0.crew_loan', null)->json('data');
    ($this->haul)('2026-09-05', $employee->driver_id);
    $draft = $this->postJson('/api/v1/payroll/'.$run['id'].'/rebuild')->assertOk()->json('data.lines.0');
    $limit = intdiv($draft['net_cents'] + $draft['store_deduction_cents'], 2);
    expect($draft['store_deduction_cents'])->toBe($limit)
        ->and($draft['crew_loan']['principal_cents'])->toBe(200_000 - $limit);
    ($this->approve)($run['id'])->assertOk()->assertJsonPath('data.lines.0.mart_transferred_cents', 200_000 - $limit);
    $this->getJson($ledger)->assertOk()->assertJsonPath('meta.balance_cents', 0);
});

it('groups new cutoff entries and does not refinance an unpaid converted installment', function (): void {
    $this->company->forceFill(['payroll_deduction_settings' => ['crew_loan_term' => 3]])->saveOrFail();
    $employee = ($this->hireDriver)();
    $employee->update(['sss_enrolled' => false, 'philhealth_enrolled' => false, 'pagibig_enrolled' => false, 'withholding_tax_enabled' => false]);
    ($this->haul)('2026-09-05', $employee->driver_id)->forceFill(['driver_salary_cents' => 100_001])->save();
    $draft = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
    foreach (['loan', 'other'] as $kind) {
        $this->postJson('/api/v1/payroll/crew-report/'.$employee->id.'/deductions', [
            'from' => '2026-09-01', 'to' => '2026-09-15', 'amount_cents' => 40_000, 'note' => 'Test', 'kind' => $kind,
        ])->assertCreated();
    }
    ($this->approve)($draft['id'])->assertOk()->assertJsonPath('data.lines.0.net_cents', 50_001)
        ->assertJsonPath('data.lines.0.crew_loan.principal_cents', 30_000)
        ->assertJsonPath('data.lines.0.crew_loan.total_cents', 32_700);
    ($this->haul)('2026-09-17', $employee->driver_id)->forceFill(['driver_salary_cents' => 10_000])->save();
    $next = ($this->open)(['scope' => 'crew', 'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
        ->assertCreated()->json('data');
    ($this->approve)($next['id'])->assertOk()->assertJsonPath('data.lines.0.net_cents', 5000)
        ->assertJsonPath('data.lines.0.debt_carried_forward_cents', 5900)
        ->assertJsonPath('data.lines.0.crew_loan', null);
    expect(CrewCutoffDeduction::whereNotNull('source_line_id')->count())->toBe(3);
});
