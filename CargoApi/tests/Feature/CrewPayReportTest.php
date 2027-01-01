<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\FinancialStatementService;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Delivery\Services\TripCostPostingService;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Services\FinanceService;
use App\Domain\Finance\Services\PayrollCostService;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->seed(NavigationSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(FleetSeeder::class);
    $this->seed(ChartOfAccountsSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();

    $this->crew = function (string $name, string $employment = 'company', string $role = 'driver', int $rate = 150_000): array {
        static $n = 0;

        $driver = $this->actingAs($this->admin)->postJson('/api/v1/drivers', [
            'role' => $role,
            'employment' => $employment,
            'name' => $name,
            'birth_date' => '1990-05-17',
            ...($role === 'driver' ? ['licence_no' => 'RPT-'.++$n, 'licence_expiry' => '2029-08-31'] : []),
        ])->assertCreated()->json('data');

        if ($driver['employee_id'] !== null) {
            payContract(Employee::findOrFail($driver['employee_id']), 'per_trip', $rate, '2026-01-05');
        }

        return $driver;
    };

    $this->haul = function (string $date, string $driverId, array $helperIds = []): Trip {
        static $n = 0;

        $trip = Trip::create([
            'reference' => 'RPT-'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT),
            'origin' => 'Davao City', 'destination' => 'Tagum City', 'cargo' => 'Assorted', 'weight_kg' => 2000,
            'driver_id' => $driverId, 'status' => 'delivered', 'scheduled_at' => $date.' 07:00:00',
        ]);

        $trip->setHelpers($helperIds);

        return $trip;
    };

    $this->report = fn (string $employeeId, string $from = '2026-09-01', string $to = '2026-09-30') => $this->actingAs($this->admin)
        ->getJson("/api/v1/payroll/crew-report/{$employeeId}?from={$from}&to={$to}")
        ->assertOk()
        ->json('data');
});

it('lists delivered trips once per cutoff with all helpers and recorded pay shares', function (): void {
    $driver = ($this->crew)('Cutoff Driver');
    $helper = ($this->crew)('First Helper', role: 'helper');
    $other = ($this->crew)('Second Helper', role: 'helper');
    $trip = ($this->haul)('2026-08-31', $driver['id'], [$helper['id'], $other['id']]);
    $trip->update(['driver_salary_cents' => 150_000, 'helper_salary_cents' => 90_001]);
    DeliveryLog::create(['trip_id' => $trip->id, 'status' => 'delivered', 'delivered_at' => '2026-09-01 07:00:00']);
    ($this->haul)('2026-09-16', $driver['id'], [$helper['id']]);
    ($this->haul)('2026-09-08', $driver['id'])->update(['status' => 'scheduled']);
    Driver::findOrFail($other['id'])->delete();

    $this->actingAs($this->admin)->getJson('/api/v1/payroll/crew-report/trips?from=2026-09-01&to=2026-09-15')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reference', $trip->reference)
        ->assertJsonPath('data.0.on', '2026-09-01')
        ->assertJsonPath('data.0.driver.name', 'Cutoff Driver')
        ->assertJsonPath('data.0.driver.salary_cents', 150_000)
        ->assertJsonPath('data.0.helpers.0.salary_cents', 45_001)
        ->assertJsonPath('data.0.helpers.1.name', 'Second Helper')
        ->assertJsonPath('data.0.helpers.1.salary_cents', 45_000)
        ->assertJsonMissingPath('data.0.run');

    $this->getJson('/api/v1/payroll/crew-report/trips?from=2026-09-01&to=2026-09-14')->assertUnprocessable();
});

it('shows posted Mart balances for previous crew cutoffs awaiting payroll', function (): void {
    $this->travelTo(Carbon::parse('2026-09-21'));
    $driver = ($this->crew)('Mart Driver');
    $employeeId = $driver['employee_id'];
    ($this->haul)('2026-09-20', $driver['id']);
    $this->postJson("/api/v1/payroll/store-credits/employees/{$employeeId}", [
        'kind' => 'charge', 'charged_on' => '2026-09-20', 'amount_cents' => 32_300,
    ])->assertCreated();
    $report = fn (string $from, string $to): array => collect($this->getJson("/api/v1/payroll/crew-report/salaries?from={$from}&to={$to}")
        ->assertOk()->json('data'))->firstWhere('employee_id', $employeeId)['mart'];

    expect($report('2026-09-01', '2026-09-15'))->toMatchArray([
        'cutoff_balance_cents' => 32_300, 'later_balance_cents' => 0, 'deduction_cents' => 0,
    ]);
    expect($report('2026-09-16', '2026-09-30'))->toMatchArray([
        'cutoff_balance_cents' => 32_300, 'later_balance_cents' => 0, 'deduction_cents' => 0,
    ]);

    $this->postJson('/api/v1/payroll', [
        'scope' => 'crew', 'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30',
    ])->assertCreated();
    expect($report('2026-09-16', '2026-09-30')['deduction_cents'])->toBe(32_300);
});

it('keeps reference deductions with their employee and payroll cutoff without a pay run', function (): void {
    $helper = ($this->crew)('Cutoff Helper', role: 'helper');
    $dates = ['from' => '2026-09-01', 'to' => '2026-09-15'];
    $path = '/api/v1/payroll/crew-report';
    $payload = [...$dates, 'kind' => 'cash_advance', 'amount_cents' => 25_000, 'note' => 'September advance'];

    $this->actingAs($this->admin)->postJson("{$path}/{$helper['employee_id']}/deductions", $payload)
        ->assertCreated()->assertJsonPath('data.amount_cents', 25_000);
    $this->getJson("{$path}/deductions?".http_build_query($dates))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee_id', $helper['employee_id'])
        ->assertJsonPath('data.0.note', 'September advance');
    $this->getJson("{$path}/deductions?from=2026-09-16&to=2026-09-30")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("{$path}/{$helper['employee_id']}/deductions", [...$payload, 'kind' => 'other', 'note' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->actingAs(User::where('email', 'marco@cargorush.ph')->firstOrFail())
        ->postJson("{$path}/{$helper['employee_id']}/deductions", $payload)->assertForbidden();
    Employee::findOrFail($helper['employee_id'])->delete();
    $this->actingAs($this->admin)->getJson("{$path}/deductions?".http_build_query($dates))
        ->assertOk()->assertJsonPath('data.0.employee.driver_id', $helper['id']);
});

describe('the roster', function (): void {
    it('lists company drivers and helpers with their rate, and not a sub-contractor’s driver', function (): void {
        ($this->crew)('Marco Villanueva');
        ($this->crew)('Pedro Santos', role: 'helper', rate: 50_000);
        ($this->crew)('Rey Ortega', 'subcontractor');

        $rows = collect($this->actingAs($this->admin)->getJson('/api/v1/payroll/crew-report')->assertOk()->json('data'))
            ->keyBy('name');

        expect($rows->has('Rey Ortega'))->toBeFalse()
            ->and($rows['Marco Villanueva']['role'])->toBe('driver')
            ->and($rows['Marco Villanueva']['pay_basis'])->toBe('per_trip')
            ->and($rows['Marco Villanueva']['rate_cents'])->toBe(150_000)
            ->and($rows['Pedro Santos']['role'])->toBe('helper')
            ->and($rows['Pedro Santos']['rate_cents'])->toBe(50_000);
    });

    it('says which hired truck somebody is holding right now', function (): void {
        $driver = ($this->crew)('Marco Villanueva');

        $this->actingAs($this->admin)->postJson('/api/v1/vehicles', [
            'plate' => 'RPT 0001', 'model' => 'Fuso', 'registration_no' => 'LTO-RPT-1', 'capacity_kg' => 9000,
            'arrangement' => 'rented', 'rent_cents' => 4_000_000, 'driver_id' => $driver['id'],
        ])->assertCreated();

        $row = collect($this->actingAs($this->admin)->getJson('/api/v1/payroll/crew-report')->json('data'))
            ->firstWhere('driver_id', $driver['id']);

        expect($row['holding_plate'])->toBe('RPT 0001')
            ->and($row['holding_arrangement_label'])->toBe('Rented')
            ->and($row['holding_since'])->toBe(now()->toDateString());
    });

    it('is closed to anybody without payroll.view', function (): void {
        $driverUser = User::where('email', 'marco@cargorush.ph')->firstOrFail();

        $this->actingAs($driverUser)->getJson('/api/v1/payroll/crew-report')->assertForbidden();
    });
});

it('shows drivers and helpers with their individual trip salaries in the selected payroll cutoff', function (): void {
    $first = ($this->crew)('Marco Villanueva', rate: 80_000);
    $second = ($this->crew)('Jorge Reyes');
    $helper = ($this->crew)('Pedro Santos', role: 'helper');
    $otherHelper = ($this->crew)('Juan Cruz', role: 'helper');
    ($this->crew)('Rey Ortega', 'subcontractor');
    $paidTrip = ($this->haul)('2026-09-03', $first['id'], [$helper['id'], $otherHelper['id']]);
    $paidTrip->update(['driver_salary_cents' => 90_000, 'helper_salary_cents' => 25_001]);
    ($this->haul)('2026-09-04', $first['id']);
    ($this->haul)('2026-09-05', $first['id'])->update(['driver_salary_cents' => 0]);
    ($this->haul)('2026-09-16', $first['id'])->update(['driver_salary_cents' => 10_000]);

    $run = $this->postJson('/api/v1/payroll', [
        'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
    ])->assertCreated()->json('data');
    $this->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();
    $paidTrip->update(['driver_id' => $second['id'], 'driver_salary_cents' => 10_000]);
    $paidTrip->setHelpers([$otherHelper['id']]);

    $url = '/api/v1/payroll/crew-report/drivers?from=2026-09-01&to=2026-09-15';
    $drivers = collect($this->getJson($url)->assertOk()->json('data'))->keyBy('name');
    $record = $drivers['Marco Villanueva'];

    expect($drivers->has('Pedro Santos'))->toBeFalse()
        ->and($drivers->has('Rey Ortega'))->toBeFalse()
        ->and($drivers['Jorge Reyes']['trips'])->toBeEmpty()
        ->and($record['recorded_cents'])->toBe(90_000)
        ->and($record['trip_pay_cents'])->toBe(170_000)
        ->and($record['run']['status'])->toBe('approved')
        ->and(array_column($record['trips'], 'salary_cents'))->toBe([90_000, null, 0])
        ->and(array_column($record['trips'], 'pay_cents'))->toBe([90_000, 80_000, 0]);

    $salaryUrl = '/api/v1/payroll/crew-report/salaries?from=2026-09-01&to=2026-09-15';
    $crew = collect($this->getJson($salaryUrl)->assertOk()->json('data'))->keyBy('name');
    expect($crew['Marco Villanueva']['role_label'])->toBe('Driver')
        ->and($crew['Pedro Santos']['role_label'])->toBe('Helper')
        ->and($crew['Pedro Santos']['driver_id'])->toBe($helper['id'])
        ->and($crew['Pedro Santos']['recorded_cents'])->toBe(12_501)
        ->and($crew['Juan Cruz']['recorded_cents'])->toBe(12_500)
        ->and($crew['Pedro Santos']['trips'][0]['seat'])->toBe('helper');

    $this->getJson('/api/v1/payroll/crew-report/salaries?from=2026-09-01&to=2026-09-30')->assertUnprocessable();
    $this->actingAs(User::where('email', 'marco@cargorush.ph')->firstOrFail())->getJson($salaryUrl)->assertForbidden();
});

it('splits recorded helper salaries to the cent and shows each helper’s cutoff pay and deductions', function (): void {
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $driver = ($this->crew)('Marco Villanueva');
    $first = ($this->crew)('Pedro Santos', role: 'helper', rate: 50_000);
    $second = ($this->crew)('Juan Reyes', role: 'helper', rate: 50_000);

    $split = ($this->haul)('2026-09-03', $driver['id'], [$first['id'], $second['id']]);
    $split->update([
        'helper_salary_cents' => 10_000, 'driver_salary_cents' => 120_000,
        'vehicle_id' => Vehicle::where('plate', 'NCR 4412')->firstOrFail()->id,
    ]);
    $log = DeliveryLog::create(['trip_id' => $split->id, 'delivered_at' => '2026-09-03 12:00:00', 'status' => 'delivered']);
    app(TripCostPostingService::class)->sync($log);
    ($this->haul)('2026-09-10', $driver['id'], [$first['id']])->update(['helper_salary_cents' => 60_000]);
    ($this->haul)('2026-09-11', $driver['id'], [$first['id']]);
    ($this->haul)('2026-09-12', $driver['id'], [$second['id']])->update(['helper_salary_cents' => 0]);

    $run = $this->actingAs($this->admin)->postJson('/api/v1/payroll', [
        'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
    ])->assertCreated()->json('data');
    $salaryUrl = "/api/v1/trips/{$split->id}/crew-salaries";
    $this->patchJson($salaryUrl, [])->assertUnprocessable();
    $this->patchJson($salaryUrl, ['helper_salary_cents' => -1])->assertUnprocessable();
    $this->patchJson($salaryUrl, ['helper_salary_cents' => 90_001, 'status' => 'cancelled'])->assertOk()
        ->assertJsonPath('data.status', 'delivered')
        ->assertJsonPath('data.driver_salary_cents', 120_000)
        ->assertJsonPath('data.helper_salary_cents', 90_001);
    $run = $this->postJson("/api/v1/payroll/{$run['id']}/rebuild")->assertOk()->json('data');
    $lines = collect($run['lines'])->keyBy('employee_id');
    $line = $lines[$first['employee_id']];

    expect($line['basic_cents'])->toBe(155_001)
        ->and($lines[$second['employee_id']]['basic_cents'])->toBe(45_000)
        ->and($lines[$driver['employee_id']]['basic_cents'])->toBe(570_000);

    $this->actingAs($this->admin)->patchJson("/api/v1/payroll/{$run['id']}/lines/{$line['id']}", [
        'other_deductions_cents' => 5_000, 'deduction_note' => 'Cash advance',
    ])->assertOk();
    $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();
    $paid = $this->postJson("/api/v1/payroll/{$run['id']}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])->assertOk()->json('data');

    $accrued = Account::where('code', config('cargo.accounting.auto_post.accounts.crew_pay_accrued'))->firstOrFail();
    $journal = JournalEntry::findOrFail($paid['journal_entry_id']);
    $cost = app(PayrollCostService::class)->paidBetween(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'))->sole();
    expect($cost['sheet_cents'])->toBe(210_001)
        ->and((int) $journal->lines()->where('account_id', $accrued->id)->sum('debit_cents'))->toBe(210_001);

    $split->setHelpers([$second['id']]);

    $cutoff = collect(($this->report)($first['employee_id'])['cutoffs'])->keyBy('start')['2026-09-01'];
    expect(array_column($cutoff['trips'], 'salary_cents'))->toBe([45_001, 60_000, null])
        ->and(array_column($cutoff['trips'], 'pay_cents'))->toBe([45_001, 60_000, 50_000])
        ->and($cutoff['trip_salary_cents'])->toBe(105_001)
        ->and($cutoff['run']['deductions'])->toContain(['label' => 'Cash advance', 'amount_cents' => 5_000])
        ->and($cutoff['run']['net_cents'])->toBe($cutoff['run']['gross_cents'] - $cutoff['run']['deductions_cents']);

    Employee::findOrFail($first['employee_id'])->delete();
    Driver::findOrFail($first['id'])->delete();

    $archived = ($this->report)($first['employee_id']);
    expect($archived['employee']['role_label'])->toBe('Helper')
        ->and(collect($archived['cutoffs'])->keyBy('start')['2026-09-01']['run'])->toBe($cutoff['run']);
});

it('reconciles payroll and expense reports when posted trip salaries are corrected after approval', function (): void {
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $driver = ($this->crew)('Marco Villanueva');
    $helper = ($this->crew)('Pedro Santos', role: 'helper');
    $trip = ($this->haul)('2026-09-03', $driver['id'], [$helper['id']]);
    $trip->update([
        'driver_salary_cents' => 100_000, 'helper_salary_cents' => 80_000, 'allowance_cents' => 20_000, 'toll_cents' => 1_000,
        'vehicle_id' => Vehicle::where('plate', 'NCR 4412')->firstOrFail()->id,
    ]);
    $log = DeliveryLog::create(['trip_id' => $trip->id, 'delivered_at' => '2026-09-03 12:00:00', 'status' => 'delivered']);
    $tollExpenseId = app(TripCostPostingService::class)->sync($log)->posted_toll_expense_id;

    $run = $this->actingAs($this->admin)->postJson('/api/v1/payroll', [
        'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
    ])->assertCreated()->json('data');
    $this->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();

    $salaryUrl = "/api/v1/trips/{$trip->id}/crew-salaries";
    $this->patchJson($salaryUrl, ['helper_salary_cents' => null])->assertOk()
        ->assertJsonPath('data.helper_salary_cents', null);
    for ($retry = 0; $retry < 2; $retry++) {
        $this->patchJson($salaryUrl, ['driver_salary_cents' => 30_000, 'helper_salary_cents' => 0])->assertOk();
    }
    expect($log->refresh()->posted_toll_expense_id)->toBe($tollExpenseId);
    $payrollCosts = app(PayrollCostService::class);
    $unpaid = collect($payrollCosts->owedAsOf(now(), current: true))->firstWhere('id', $run['id']);
    expect($unpaid['costed_cents'])->toBe(30_000);

    $paid = $this->postJson("/api/v1/payroll/{$run['id']}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])->assertOk()->json('data');
    $journal = JournalEntry::findOrFail($paid['journal_entry_id']);
    $accrued = Account::where('code', config('cargo.accounting.auto_post.accounts.crew_pay_accrued'))->firstOrFail();
    $from = Carbon::parse('2026-09-01');
    $to = Carbon::parse('2026-09-30');
    $cost = $payrollCosts->paidBetween($from, $to)->sole();
    expect(collect($paid['lines'])->sum('basic_cents'))->toBe(180_000)
        ->and((int) $journal->lines()->where('account_id', $accrued->id)->sum('debit_cents'))->toBe(30_000)
        ->and($cost['wages_cents'])->toBe(150_000);

    $expenses = $this->getJson('/api/v1/finance/expense-lines?from=2026-09-01&to=2026-09-30')
        ->assertOk()->json('data');
    $truck = $this->getJson('/api/v1/finance/truck-report?period=month&date=2026-09-15')->assertOk()->json('data');
    $summary = app(FinanceService::class)->periodRollup($from, $to)['totals'];
    $accounts = app(FinancialStatementService::class)->incomeStatement($from, $to);
    expect($expenses['total_cents'])->toBe(201_000 + $cost['employer_cents'])
        ->and($truck['totals']['expenses_cents'])->toBe($expenses['total_cents'])
        ->and($summary['total_expenses_cents'])->toBe($expenses['total_cents'])
        ->and($accounts['expenses']['total_cents'])->toBe($expenses['total_cents']);
});

describe('one person’s trips per cutoff', function (): void {
    it('splits the trips into cutoffs and works the pay out from the rate', function (): void {
        $driver = ($this->crew)('Marco Villanueva');
        $helper = ($this->crew)('Pedro Santos', role: 'helper', rate: 50_000);

        ($this->haul)('2026-09-03', $driver['id'], [$helper['id']]);
        ($this->haul)('2026-09-10', $driver['id']);
        ($this->haul)('2026-09-20', $driver['id'], [$helper['id']]);

        $report = ($this->report)($driver['employee_id']);
        $cutoffs = collect($report['cutoffs'])->keyBy('start');

        expect($report['employee']['name'])->toBe('Marco Villanueva')
            ->and($cutoffs)->toHaveCount(2)
            ->and($cutoffs['2026-09-01']['counted_trips'])->toBe(2)
            ->and($cutoffs['2026-09-01']['expected_cents'])->toBe(300_000)
            ->and($cutoffs['2026-09-01']['trips'][0]['seat'])->toBe('driver')
            ->and($cutoffs['2026-09-01']['run'])->toBeNull()
            ->and($cutoffs['2026-09-16']['counted_trips'])->toBe(1)
            ->and($cutoffs['2026-09-16']['expected_cents'])->toBe(150_000)
            ->and($report['totals']['trips'])->toBe(3)
            ->and($report['totals']['expected_cents'])->toBe(450_000);

        $helperReport = ($this->report)($helper['employee_id']);

        expect($helperReport['totals']['trips'])->toBe(2)
            ->and($helperReport['totals']['expected_cents'])->toBe(100_000)
            ->and(collect($helperReport['cutoffs'])->keyBy('start')['2026-09-01']['trips'][0]['seat'])->toBe('helper');
    });

    it('marks the trips withheld while they held a hired truck, and says why', function (): void {
        $driver = ($this->crew)('Marco Villanueva');

        $truck = $this->actingAs($this->admin)->postJson('/api/v1/vehicles', [
            'plate' => 'RPT 0002', 'model' => 'Fuso', 'registration_no' => 'LTO-RPT-2', 'capacity_kg' => 9000,
            'arrangement' => 'rented', 'rent_cents' => 4_000_000,
        ])->assertCreated()->json('data');

        ($this->haul)('2026-09-03', $driver['id']);
        ($this->haul)('2026-09-08', $driver['id']);

        $this->travelTo(Carbon::parse('2026-09-06 09:00:00'), fn () => $this->actingAs($this->admin)
            ->patchJson("/api/v1/vehicles/{$truck['id']}", ['driver_id' => $driver['id']])->assertOk());

        $cutoff = collect(($this->report)($driver['employee_id'])['cutoffs'])->keyBy('start')['2026-09-01'];
        $trips = collect($cutoff['trips'])->keyBy('on');

        expect($cutoff['counted_trips'])->toBe(1)
            ->and($cutoff['withheld_trips'])->toBe(1)
            ->and($cutoff['expected_cents'])->toBe(150_000)
            ->and($trips['2026-09-03']['counted'])->toBeTrue()
            ->and($trips['2026-09-08']['counted'])->toBeFalse()
            ->and($trips['2026-09-08']['withheld_reason'])->toContain('RPT 0002')
            ->and($cutoff['hired_out'][0]['from'])->toBe('2026-09-06');
    });

    it('compares the rate with what the crew run actually paid', function (): void {
        $driver = ($this->crew)('Marco Villanueva');
        ($this->haul)('2026-09-03', $driver['id']);

        $run = $this->actingAs($this->admin)->postJson('/api/v1/payroll', [
            'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
        ])->assertCreated()->json('data');

        $agreeing = collect(($this->report)($driver['employee_id'])['cutoffs'])->keyBy('start')['2026-09-01'];

        expect($agreeing['run']['reference'])->toBe($run['reference'])
            ->and($agreeing['run']['on_run'])->toBeTrue()
            ->and($agreeing['run']['basic_cents'])->toBe(150_000)
            ->and($agreeing['run']['agrees'])->toBeTrue()
            ->and($agreeing['trips'][0]['paid_on_run'])->toBe($run['reference']);

        ($this->haul)('2026-09-10', $driver['id']);

        $stale = collect(($this->report)($driver['employee_id'])['cutoffs'])->keyBy('start')['2026-09-01'];

        expect($stale['expected_cents'])->toBe(300_000)
            ->and($stale['run']['agrees'])->toBeFalse();
    });

    it('keeps an existing crew run accessible after the company cutoff dates change', function (): void {
        $driver = ($this->crew)('Marco Villanueva');
        ($this->haul)('2026-09-03', $driver['id']);
        $run = $this->actingAs($this->admin)->postJson('/api/v1/payroll', [
            'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
        ])->assertCreated()->json('data');

        $this->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();
        $this->patchJson('/api/v1/company', ['payroll_cutoff_days' => [5, 15, 25]])->assertOk();

        $report = ($this->report)($driver['employee_id']);
        $historical = collect($report['historical_runs'])->sole();
        expect($historical['id'])->toBe($run['id'])
            ->and($historical['start'])->toBe('2026-09-01')
            ->and($historical['end'])->toBe('2026-09-15')
            ->and($historical['on_run'])->toBeTrue()
            ->and($historical['basic_cents'])->toBe(150_000)
            ->and(collect($report['cutoffs'])->pluck('run.id')->filter()->contains($run['id']))->toBeFalse();
    });

    it('refuses an office employee, who has no trips to list', function (): void {
        $office = $this->actingAs($this->admin)->postJson('/api/v1/employees', [
            'first_name' => 'Elena', 'last_name' => 'Bautista', 'position' => 'Office Staff',
            'contact' => '0917 555 0199', 'hired_on' => '2026-01-05', 'amount_cents' => 3_000_000,
        ])->assertCreated()->json('data');

        $this->actingAs($this->admin)->getJson("/api/v1/payroll/crew-report/{$office['id']}")->assertNotFound();
    });
});

it('reports active employment and both assigned crew positions independently of trips', function (): void {
    $dual = ($this->crew)('Dual Crew');
    $inactive = ($this->crew)('Former Crew');
    Employee::findOrFail($dual['employee_id'])->update([
        'position_id' => Position::where('key', 'driver')->sole()->id,
        'additional_position_ids' => [Position::where('key', 'helper')->sole()->id],
    ]);
    Employee::findOrFail($inactive['employee_id'])->update(['status' => 'inactive']);
    $rows = collect($this->getJson('/api/v1/payroll/crew-report/salaries?from=2026-09-01&to=2026-09-15')
        ->assertOk()->json('data'))->keyBy('employee_id');
    expect($rows[$dual['employee_id']]['active_employee'])->toBeTrue()
        ->and($rows[$dual['employee_id']]['crew_roles'])->toEqualCanonicalizing(['driver', 'helper'])
        ->and($rows[$inactive['employee_id']]['active_employee'])->toBeFalse();
});
