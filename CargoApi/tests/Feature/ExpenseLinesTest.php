<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Customer\Models\Customer;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Models\Truck;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\Services\TruckRentService;
use Database\Seeders\ExpenseCategorySeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->creditCard = PaymentSource::create(['name' => 'Fleet Visa', 'kind' => 'credit_card', 'last_four' => '0412']);
    $this->fundCashFlow(checking: 2_000_000);
    $this->seed(PermissionSeeder::class);
    $this->seed(NavigationSeeder::class);
    $this->seed(ExpenseCategorySeeder::class);

    app(CompanyProvisioner::class)->provision($this->company);

    $this->admin = User::create([
        'name' => 'Owner', 'email' => 'owner@test.test',
        'password' => 'password', 'role' => 'administrator',
    ]);

    $this->truck = Truck::create(['label' => 'Truck 1', 'plate' => 'MAR1390', 'position' => 1]);
    $this->supplier = Customer::create(['name' => 'Northern Mindanao Haulage', 'contact' => '0917 222 0044']);

    $this->day = fn (string $date, array $costs = []) => LedgerEntry::create([
        'truck_id' => $this->truck->getKey(),
        'date' => $date,
        'route' => 'CDO – Iligan',
        'trip_income_cents' => 10_000_000,
        'fuel_cents' => 0,
        'driver_salary_cents' => 0,
        'helper_salary_cents' => 0,
        'maintenance_cents' => 0,
        'allowance_cents' => 0,
        ...$costs,
    ]);

    $this->spend = fn (string $date, int $cents, array $extra = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/expenses', [
            ...(! empty($extra['is_credit_card_charge']) ? [] : ['cash_flow_payment_source' => 'checking', 'budget_subcategory' => 'Operational']),
            'category_id' => ExpenseCategory::where('key', 'office')->firstOrFail()->id,
            'date' => $date,
            'amount_cents' => $cents,
            ...$extra,
        ])->assertCreated();

    $this->paidBill = function (int $cents, string $paidOn): void {
        $bill = $this->actingAs($this->admin)->postJson('/api/v1/billing', [
            'payee' => 'Northern Mindanao Haulage',
            'customer_id' => $this->supplier->id,
            'issued_at' => '2026-07-01',
            'due_at' => '2026-07-01',
            'amount_cents' => $cents,
            'direction' => 'payable',
        ])->assertCreated()->json('data');

        $this->actingAs($this->admin)->postJson('/api/v1/payments', [
            'customer_id' => $this->supplier->id,
            'direction' => 'payable',
            'funding_source' => 'checking', 'budget_subcategory' => 'Operational',
            'amount_cents' => $cents,
            'paid_on' => $paidOn,
            'method' => 'bank_transfer',
            'allocations' => [['invoice_id' => $bill['id'], 'amount_cents' => $cents]],
        ])->assertCreated();
    };

    $this->payout = fn (int $cents, string $on) => WalletEntry::create([
        'trucker_id' => Trucker::factory()->approved()->create(['name' => 'Boyet Aquino'])->getKey(),
        'kind' => WalletEntryKind::Payout->value,
        'status' => StatusValue::Paid->value,
        'amount_cents' => -$cents,
        'occurred_on' => $on,
    ]);

    $this->lines = fn () => $this->actingAs($this->admin)
        ->getJson('/api/v1/finance/expense-lines?from=2026-07-01&to=2026-09-30')
        ->assertOk()
        ->json('data');

    $this->quarterTotal = fn () => $this->actingAs($this->admin)
        ->getJson('/api/v1/finance/summary?year=2026&quarter=q3')
        ->assertOk()
        ->json('data.totals.total_expenses_cents');
});

it('adds up to the Summary total, with every source in it', function (): void {
    ($this->day)('2026-07-15', ['fuel_cents' => 620_000, 'driver_salary_cents' => 150_000]);
    ($this->spend)('2026-08-02', 1_200_000);
    ($this->paidBill)(640_000, '2026-08-20');
    ($this->payout)(380_000, '2026-09-05');

    $report = ($this->lines)();

    expect($report['total_cents'])->toBe(($this->quarterTotal)())
        ->and($report['total_cents'])->toBe(620_000 + 150_000 + 1_200_000 + 640_000)
        ->and(array_column($report['lines'], 'source'))
        ->toBe(['supplier_bill', 'expense', 'sheet', 'sheet']);
});

it('counts a card charge on its purchase date exactly once before and after settlement', function (): void {

    $id = ($this->spend)('2026-07-15', 45_000, ['is_credit_card_charge' => true, 'payment_source_id' => $this->creditCard->id])
        ->assertJsonPath('data.status', 'pending')->json('data.id');
    ($this->spend)('2026-07-16', 10_000, ['status' => 'pending']);
    ($this->spend)('2026-07-17', 20_000, ['is_credit_card_charge' => true, 'payment_source_id' => $this->creditCard->id, 'status' => 'cancelled']);
    ($this->spend)('2026-06-30', 30_000, ['is_credit_card_charge' => true, 'payment_source_id' => $this->creditCard->id]);

    $assertOverview = function (string $paidWith) use ($id): void {
        $this->getJson('/api/v1/expenses/overview?from=2026-07-01&to=2026-07-31')
            ->assertOk()->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.record_id', $id)
            ->assertJsonPath('data.lines.0.date', '2026-07-15')
            ->assertJsonPath('data.lines.0.paid_with', $paidWith)
            ->assertJsonPath('data.lines.0.credit_card_label', $this->creditCard->label())
            ->assertJsonPath('data.lines.0.budget_subcategory', $paidWith === 'Credit card' ? null : 'Operational')
            ->assertJsonPath('data.total_cents', 45_000);
        expect(($this->quarterTotal)())->toBe(45_000);
    };

    $assertOverview('Credit card');
    $this->postJson("/api/v1/expenses/{$id}/settle", ['funding_source' => 'checking', 'budget_subcategory' => 'Operational'])->assertOk();
    $assertOverview('Credit card · settled from Checking');
    $this->admin->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $this->actingAs($this->admin)->getJson('/api/v1/shareholders/cash-flow/history?type=payables')
        ->assertOk()->assertJsonPath('data.entries.0.funding_source', 'checking')
        ->assertJsonPath('data.entries.0.budget_subcategory', 'Operational');
});

it('groups rental and subcontract costs and shows the truck payment without counting it again', function (): void {
    $vehicle = Vehicle::create([
        'plate' => 'MAR1390', 'model' => 'Hino', 'registration_no' => 'SUB-1390', 'capacity_kg' => 5000,
        'arrangement' => VehicleArrangement::SubContracted,
    ]);
    $this->truck->update(['vehicle_id' => $vehicle->id]);
    ($this->day)('2026-07-15', ['owner_share_cents' => 50_000, 'helper_salary_cents' => 4_000]);
    $rent = ExpenseCategory::create(['key' => TruckRentService::CATEGORY_KEY, 'name' => 'Truck rental']);
    ($this->spend)('2026-07-20', 80_000, ['category_id' => $rent->id]);
    ($this->spend)('2026-07-21', 90_000, ['category_id' => $rent->id, 'status' => 'pending']);
    ($this->payout)(50_000, '2026-07-22');

    $overview = $this->getJson('/api/v1/expenses/overview?from=2026-07-01&to=2026-07-31')
        ->assertOk()->assertJsonPath('data.total_cents', 134_000)
        ->assertJsonCount(1, 'data.truck_payments')
        ->assertJsonPath('data.truck_payments.0.amount_cents', 50_000)
        ->json('data');

    expect(collect($overview['lines'])->pluck('amount_cents', 'category')->all())->toBe([
        'Truck rental' => 80_000, 'Payroll' => 4_000, 'Subcontracted trucks' => 50_000,
    ])->and($overview['total_cents'])->toBe(($this->quarterTotal)());
});

it('splits a sheet day into one row per cost column, and skips the empty ones', function (): void {
    ($this->day)('2026-07-15', ['fuel_cents' => 620_000, 'allowance_cents' => 50_000]);

    $lines = ($this->lines)()['lines'];

    expect(array_column($lines, 'kind'))->toEqualCanonicalizing(['Fuel', 'Allowance'])
        ->and($lines[0]['truck'])->toBe('MAR1390')
        ->and($lines[0]['description'])->toBe('CDO – Iligan');
});

it('leaves out what the total leaves out', function (): void {
    ($this->day)('2026-06-30', ['fuel_cents' => 500_000]);
    ($this->spend)('2026-10-01', 90_000);
    ($this->spend)('2026-08-01', 70_000, ['status' => 'cancelled']);
    $this->actingAs($this->admin)->postJson('/api/v1/billing', [
        'payee' => 'Northern Mindanao Haulage',
        'customer_id' => $this->supplier->id,
        'issued_at' => '2026-07-01',
        'due_at' => '2026-07-01',
        'amount_cents' => 640_000,
        'direction' => 'payable',
    ])->assertCreated();

    $report = ($this->lines)();

    expect($report['lines'])->toBe([])
        ->and($report['total_cents'])->toBe(0)
        ->and(($this->quarterTotal)())->toBe(0);
});

it('is closed to someone without finance access', function (): void {
    $driver = User::create([
        'name' => 'Driver', 'email' => 'driver@test.test',
        'password' => 'password', 'role' => 'driver',
    ]);

    $this->actingAs($driver)->getJson('/api/v1/finance/expense-lines')->assertForbidden();
    $this->getJson('/api/v1/expenses/overview')->assertForbidden();
});
