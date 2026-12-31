<?php

declare(strict_types=1);

use App\Domain\Billing\Models\Payment;
use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Models\Truck;
use App\Domain\Finance\Services\RentalSettlementPdf;
use App\Domain\Fuel\Models\FuelRecord;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\MaintenanceJob;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(NavigationSeeder::class);

    app(CompanyProvisioner::class)->provision($this->company);

    $this->admin = User::create([
        'name' => 'Owner', 'email' => 'owner@test.test',
        'password' => 'password', 'role' => 'administrator',
    ]);

    $this->supplier = Customer::create([
        'name' => 'Northern Mindanao Haulage',
        'contact' => '0917 222 0044',
        'tin' => '456-789-012-0000',
    ]);

    $this->bill = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/billing', [
            'payee' => 'Northern Mindanao Haulage',
            'customer_id' => $this->supplier->id,
            'issued_at' => now()->toDateString(),
            'due_at' => now()->addDays(15)->toDateString(),
            'amount_cents' => 800_000,
            'direction' => 'payable',
            ...$overrides,
        ]);

    $this->payOut = fn (string $invoice, int $amount, array $options = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/payments', [
            'customer_id' => $this->supplier->id,
            'direction' => 'payable',
            'amount_cents' => $amount,
            'paid_on' => now()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'TT-90218',
            'funding_source' => 'checking', 'budget_subcategory' => 'Operational',
            'allocations' => [['invoice_id' => $invoice, 'amount_cents' => $amount]],
            ...$options,
        ]);
});

it('prints only the SOA for a valid settled rental including expenses through month end', function (): void {
    $this->travelTo(Carbon::parse('2026-12-31 08:00:00', 'UTC'));
    $this->fundCashFlow(cashOnHand: 5_000_000);
    $this->company->forceFill(['code' => 'cargorush-trucking-services', 'logo_path' => null, 'tin' => '123-456-789'])->save();
    $category = ExpenseCategory::create(['name' => 'Truck rent', 'key' => 'truck-rental']);
    $vehicle = Vehicle::create(['plate' => 'ABC 123', 'model' => 'Hino', 'registration_no' => 'ABC 123', 'capacity_kg' => 4000]);
    $truck = Truck::create(['label' => 'Rental truck', 'vehicle_id' => $vehicle->id]);
    $trip = Trip::create([
        'customer_id' => $this->supplier->id, 'vehicle_id' => $vehicle->id, 'origin' => 'Iponan',
        'destination' => 'Iligan', 'cargo' => 'Rice', 'weight_kg' => 1000, 'status' => 'delivered',
        'scheduled_at' => now(), 'price_cents' => 500000, 'currency' => 'PHP',
    ]);
    DeliveryLog::create(['trip_id' => $trip->id, 'delivered_at' => now(), 'fuel_cost_cents' => 427616]);
    LedgerEntry::create(['truck_id' => $truck->id, 'date' => now()->toDateString(), 'fuel_cents' => 1478014]);
    FuelRecord::create([
        'vehicle_id' => $vehicle->id, 'litres' => 126.55, 'amount_cents' => 1050398,
        'logged_at' => now(), 'status' => 'active', 'odometer_km' => 12000, 'receipt_no' => 'RENT-001',
    ])->forceFill(['posted_truck_id' => $truck->id, 'posted_on' => now()->toDateString(), 'posted_cents' => 1050398])->save();
    $fees = ExpenseCategory::create(['name' => 'Parking', 'key' => 'test-parking']);
    Expense::create([
        'category_id' => $fees->id, 'vehicle_id' => $vehicle->id, 'date' => now()->toDateString(),
        'currency' => 'PHP', 'amount_cents' => 12500, 'status' => 'active',
    ]);
    foreach (['2026-11-30', '2027-01-01'] as $outsideMonth) {
        Expense::create([
            'category_id' => $fees->id, 'vehicle_id' => $vehicle->id, 'date' => $outsideMonth,
            'currency' => 'PHP', 'amount_cents' => 20000, 'status' => 'active',
        ]);
    }
    $expense = Expense::create([
        'truck_id' => $truck->id, 'vehicle_id' => $vehicle->id,
        'category_id' => $category->id, 'date' => now()->toDateString(), 'payee' => 'Test Owner',
        'currency' => 'PHP', 'amount_cents' => 5_000_000, 'status' => 'pending', 'reference' => 'RENT ABC 123',
    ]);
    $this->actingAs($this->admin);
    $url = fn ($id) => "/api/v1/finance/payables/settlements/{$id}/documents.pdf";
    $this->get($url($expense->id))->assertNotFound();
    $payment = $this->postJson("/api/v1/expenses/{$expense->id}/settle", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])
        ->assertOk()->json('data.cash_flow_payment_id');
    $data = app(RentalSettlementPdf::class)->data($payment);
    expect(view('pdf.rental-settlement', $data)->render())->toContain('Statement of Account',
        'Test Owner', 'PHP 50,000.00', 'RENT ABC 123', 'Cash on Hand', 'Trip reference', 'Operating expenses',
        'TRIP BILLING', 'Plate no.', 'No. of drops', 'Zone', 'Remarks', 'Total expenses excluding rent',
        'Driver salary', 'Helper salary', 'Fuel consumed (L)', 'Fuel cost', 'Allowance',
        'Trip subtotal', 'PHP 4,276.16', 'Fuel Monitoring', 'PHP 10,503.98', 'PHP 14,905.14',
        'Parking', 'PHP 125.00', 'Amount in words', 'Rental period', 'Due date', 'Approved by')
        ->not->toContain('Store description', 'Acknowledgement Receipt', 'Received by', 'Pending clearance', 'data:image/png;base64,', 'TIN 123-456-789', $this->company->name);
    expect($data['tripCosts'])->toBe(['Trip fuel' => 427616])
        ->and($data['costs'])->toBe(['Fuel Monitoring' => 1050398, 'Parking' => 12500]);
    $pdf = $this->get($url($payment))->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
    expect(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(1);
    $month = now('Asia/Manila')->format('Y-m');
    $this->getJson('/api/v1/finance/payables/history?month='.$month)->assertJsonFragment(['document_id' => $payment]);
    $this->patchJson("/api/v1/expenses/{$expense->id}", ['status' => 'cancelled'])->assertOk();
    $this->get($url($payment))->assertNotFound();
});

it('lists monthly supplier history once per payment with reversals and older unlinked payments', function (): void {
    $this->fundCashFlow(checking: 300_000);
    $this->travelTo(Carbon::parse('2026-12-20 04:00:00'));
    $bill = ($this->bill)()->assertCreated()->json('data');
    $payment = ($this->payOut)($bill['id'], 300_000, ['funding_source' => 'checking', 'budget_subcategory' => 'Operational'])->assertCreated()->json('data.id');
    Payment::create([
        'direction' => 'payable', 'customer_id' => $this->supplier->id,
        'amount_cents' => 100_000, 'paid_on' => now(), 'reference' => 'TT-older',
    ]);
    $url = '/api/v1/finance/payables/history?month=';
    $this->getJson($url.'2026-13')->assertUnprocessable();
    $this->getJson($url.'2026-11')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($url.'2026-12')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonFragment(['reference' => 'TT-older', 'source' => 'Not recorded'])
        ->assertJsonFragment(['reference' => 'TT-90218', 'source' => 'Checking', 'budget_subcategory' => 'Operational']);
    $this->deleteJson("/api/v1/payments/{$payment}")->assertNoContent();
    $rows = $this->getJson($url.'2026-12')->assertOk()->assertJsonCount(3, 'data')->json('data');
    expect(collect($rows)->sum('amount_cents'))->toBe(100_000)
        ->and(collect($rows)->firstWhere('status', 'Reversal')['amount_cents'])->toBe(-300_000);
});

it('rejects incomplete or mismatched funding and rolls back supplier allocations on insufficient funds', function (): void {
    $bill = ($this->bill)()->assertCreated()->json('data');
    $this->company->forceFill(['budget_subcategories' => ['savings' => ['Reserve']]])->save();
    $this->fundCashFlow(checking: 800_000, savings: 299_999);
    ($this->payOut)($bill['id'], 300_000, ['budget_subcategory' => null])->assertJsonValidationErrors('budget_subcategory');
    ($this->payOut)($bill['id'], 300_000, ['funding_source' => null])->assertJsonValidationErrors('funding_source');
    ($this->payOut)($bill['id'], 300_000, ['funding_source' => 'savings'])->assertJsonValidationErrors('budget_subcategory');
    ($this->payOut)($bill['id'], 300_000, ['funding_source' => 'savings', 'budget_subcategory' => 'Reserve'])
        ->assertJsonValidationErrors('amount_cents');
    $this->getJson("/api/v1/billing/{$bill['id']}")->assertOk()->assertJsonPath('data.balance_cents', 800_000);
    $this->assertDatabaseCount('payments', 0);
    $this->assertDatabaseCount('payment_allocations', 0);
    $this->assertDatabaseCount('company_cash_flow_movements', 0);
    $this->assertDatabaseHas('company_cash_flow_accounts', ['checking_balance_cents' => 800_000, 'savings_balance_cents' => 299_999]);
});

it('deducts a supplier payment from only the selected balance and reverses it on deletion', function (string $source, string $column): void {
    $bill = ($this->bill)()->assertCreated()->json('data');
    $initial = ['checking_balance_cents' => 800_000, 'cash_on_hand_cents' => 700_000, 'savings_balance_cents' => 900_000];
    $account = ['company_id' => $this->company->id];
    DB::table('company_cash_flow_accounts')->insert([...$account, ...$initial]);

    ($this->payOut)($bill['id'], 300_000, ['funding_source' => 'invalid'])->assertUnprocessable();
    $payment = ($this->payOut)($bill['id'], 300_000, ['funding_source' => $source, 'budget_subcategory' => 'Operational'])->assertCreated()->json('data.id');
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, ...$initial, $column => $initial[$column] - 300_000]);
    $this->assertDatabaseHas('company_cash_flow_movements', [
        ...$account, 'kind' => 'supplier_payment', 'reference' => $payment, 'budget_subcategory' => 'Operational', $column => -300_000,
    ]);
    $this->company->forceFill(['budget_subcategories' => [$source => ['Renamed']]])->save();
    $this->deleteJson("/api/v1/payments/{$payment}")->assertNoContent();
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, ...$initial]);
    $this->assertDatabaseHas('company_cash_flow_movements', [
        ...$account, 'kind' => 'supplier_payment_reversal', 'reference' => $payment, 'budget_subcategory' => 'Operational', $column => 300_000,
    ]);
    $this->admin->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $this->actingAs($this->admin)->getJson('/api/v1/shareholders/cash-flow/history?type=payables')
        ->assertOk()->assertJsonCount(2, 'data.entries')
        ->assertJsonPath('data.entries.0.funding_source', $source)->assertJsonPath('data.entries.0.budget_subcategory', 'Operational')
        ->assertJsonPath('data.entries.1.funding_source', $source)->assertJsonPath('data.entries.1.budget_subcategory', 'Operational');
})->with([
    'checking' => ['checking', 'checking_balance_cents'],
    'cash on hand' => ['cash_on_hand', 'cash_on_hand_cents'],
    'savings' => ['savings', 'savings_balance_cents'],
]);

it('settles a pending expense once and returns the payment to the same balance when the expense is cancelled', function (): void {
    $category = ExpenseCategory::create(['name' => 'Truck fees', 'key' => 'truck-fees']);
    $expense = Expense::create([
        'category_id' => $category->id, 'date' => now()->toDateString(),
        'currency' => 'PHP', 'amount_cents' => 25_000, 'status' => 'pending',
    ]);
    $account = ['company_id' => $this->company->id];
    DB::table('company_cash_flow_accounts')->insert([
        ...$account, 'checking_balance_cents' => 80_000, 'cash_on_hand_cents' => 60_000, 'savings_balance_cents' => 90_000,
    ]);
    $url = "/api/v1/expenses/{$expense->id}";
    $this->actingAs($this->admin)->postJson("{$url}/settle", [])->assertJsonValidationErrors('funding_source');
    $this->postJson("{$url}/settle", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson("{$url}/settle", ['funding_source' => 'checking', 'budget_subcategory' => 'Operational'])->assertConflict();
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        ...$account, 'checking_balance_cents' => 80_000, 'cash_on_hand_cents' => 35_000, 'savings_balance_cents' => 90_000,
    ]);
    $this->patchJson($url, ['status' => 'cancelled'])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        ...$account, 'checking_balance_cents' => 80_000, 'cash_on_hand_cents' => 60_000, 'savings_balance_cents' => 90_000,
    ]);
});

it('shows truck expenses and the unpaid balance of supplier bills in their cutoff', function (): void {
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00'));
    $this->company->update(['payroll_cutoff_days' => [10, 20, 31]]);
    $vehicle = Vehicle::create(['plate' => 'CUT-123', 'model' => 'Hino', 'registration_no' => 'CUT-123', 'capacity_kg' => 4000]);
    $truck = Truck::create(['label' => 'Cutoff truck', 'vehicle_id' => $vehicle->id]);
    $category = ExpenseCategory::create(['name' => 'Truck fees', 'key' => 'truck-fees']);
    $expense = ['category_id' => $category->id, 'currency' => 'PHP', 'amount_cents' => 25_000, 'status' => 'pending'];
    Expense::create([...$expense, 'truck_id' => $truck->id, 'date' => '2026-11-12']);
    Expense::create([...$expense, 'vehicle_id' => $vehicle->id, 'date' => '2026-11-05', 'scheduled_due_on' => '2026-11-20']);
    Expense::create([...$expense, 'vehicle_id' => $vehicle->id, 'date' => '2026-11-10']);
    Expense::create([...$expense, 'vehicle_id' => $vehicle->id, 'date' => '2026-11-15', 'status' => 'active']);
    Expense::create([...$expense, 'date' => '2026-11-15']);

    $bill = ($this->bill)(['issued_at' => '2026-11-20'])->assertCreated()->json('data');
    MaintenanceJob::create(['vehicle_id' => $vehicle->id, 'invoice_id' => $bill['id'], 'kind' => 'Repair', 'due_at' => '2026-11-20']);
    $this->fundCashFlow(checking: 800_000);
    ($this->payOut)($bill['id'], 300_000)->assertCreated();

    $driver = User::factory()->create(['role' => 'driver']);
    $this->actingAs($driver)->getJson('/api/v1/finance/payables/trucks')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/v1/finance/payables/trucks')->assertOk()
        ->assertJsonPath('data.start', '2026-11-11')
        ->assertJsonPath('data.end', '2026-11-20')
        ->assertJsonCount(1, 'data.trucks')
        ->assertJsonPath('data.trucks.0.plate', 'CUT-123')
        ->assertJsonPath('data.trucks.0.expense_cents', 50_000)
        ->assertJsonPath('data.trucks.0.supplier_cents', 500_000)
        ->assertJsonPath('data.total_cents', 550_000);
    $this->getJson('/api/v1/finance/payables/trucks?date=2026-11-10')->assertOk()
        ->assertJsonPath('data.total_cents', 25_000);
});

describe('entering a bill', function (): void {
    it('takes a payee and bills exactly what the supplier charged', function (): void {
        $bill = ($this->bill)()->assertCreated()->json('data');

        expect($bill['direction'])->toBe('payable')
            ->and($bill['payee'])->toBe('Northern Mindanao Haulage')
            ->and($bill['amount_cents'])->toBe(800_000)
            ->and($bill['balance_cents'])->toBe(800_000)
            ->and($bill['status'])->toBe('pending');
    });

    it('insists on a payee, since there is no customer to bill', function (): void {
        ($this->bill)(['payee' => null, 'customer_id' => null])
            ->assertStatus(422)
            ->assertJsonPath('errors.payee.0', 'A payable has to name who is being paid.');
    });

    it('does not need a customer row at all', function (): void {
        $bill = ($this->bill)(['customer_id' => null, 'payee' => 'Iponan Truck Repairs'])
            ->assertCreated()->json('data');

        expect($bill['payee'])->toBe('Iponan Truck Repairs')
            ->and($bill['customer_id'])->toBeNull();
    });
});

describe('paying it', function (): void {
    it('records a part payment and leaves the rest owing', function (): void {
        $bill = ($this->bill)()->assertCreated()->json('data');

        $this->fundCashFlow(checking: 800_000);
        ($this->payOut)($bill['id'], 300_000)->assertCreated();

        $this->actingAs($this->admin)->getJson("/api/v1/billing/{$bill['id']}")
            ->assertOk()
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.paid_cents', 300_000)
            ->assertJsonPath('data.balance_cents', 500_000);
    });

    it('closes the bill when the rest goes out', function (): void {
        $bill = ($this->bill)()->assertCreated()->json('data');

        $this->fundCashFlow(checking: 800_000);
        ($this->payOut)($bill['id'], 300_000)->assertCreated();
        ($this->payOut)($bill['id'], 500_000)->assertCreated();

        $this->actingAs($this->admin)->getJson("/api/v1/billing/{$bill['id']}")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.balance_cents', 0);

        expect(Payment::query()->where('direction', 'payable')->count())->toBe(2);
    });

    it('keeps the two directions out of each other\'s totals', function (): void {
        ($this->bill)()->assertCreated();

        $receivable = $this->actingAs($this->admin)
            ->postJson('/api/v1/billing', [
                'customer_id' => $this->supplier->id,
                'issued_at' => now()->toDateString(),
                'due_at' => now()->addDays(30)->toDateString(),
                'amount_cents' => 1_000_000,
                'direction' => 'receivable',
            ])->assertCreated()->json('data');

        $totals = $this->actingAs($this->admin)->getJson('/api/v1/billing/totals')
            ->assertOk()->json('data');

        expect($totals['payable_cents'])->toBe(800_000)
            ->and($totals['receivable_cents'])->toBe($receivable['balance_cents']);
    });
});

describe('the reports read both ways', function (): void {
    it('ages what the firm owes, from each bill\'s own due date', function (): void {
        ($this->bill)([
            'issued_at' => now()->subDays(55)->toDateString(),
            'due_at' => now()->subDays(40)->toDateString(),
        ])->assertCreated();
        ($this->bill)([
            'payee' => 'Iponan Truck Repairs',
            'customer_id' => null,
            'amount_cents' => 250_000,
        ])->assertCreated();

        $aging = $this->actingAs($this->admin)
            ->getJson('/api/v1/billing/aging?direction=payable')
            ->assertOk()->json('data');

        expect($aging['buckets']['31_60'])->toBe(800_000)
            ->and($aging['buckets']['current'])->toBe(250_000)
            ->and($aging['total_cents'])->toBe(1_050_000);

        expect($aging['by_counterparty'][0]['counterparty'])->toBe('Northern Mindanao Haulage')
            ->and($aging['by_counterparty'][0]['total_cents'])->toBe(800_000);
    });

    it('leaves the receivable aging empty when everything is a payable', function (): void {
        ($this->bill)()->assertCreated();

        $aging = $this->actingAs($this->admin)
            ->getJson('/api/v1/billing/aging?direction=receivable')
            ->assertOk()->json('data');

        expect($aging['total_cents'])->toBe(0)
            ->and($aging['by_counterparty'])->toBeEmpty();
    });

    it('gives a supplier statement that reads the way the supplier reads it', function (): void {
        $bill = ($this->bill)()->assertCreated()->json('data');
        $this->fundCashFlow(checking: 800_000);
        ($this->payOut)($bill['id'], 300_000)->assertCreated();

        $statement = $this->actingAs($this->admin)
            ->getJson("/api/v1/billing/statement/{$this->supplier->id}?direction=payable")
            ->assertOk()->json('data');

        expect($statement['title'])->toBe('Supplier Statement')
            ->and($statement['balance_label'])->toBe('Amount we owe this account')
            ->and($statement['charges_cents'])->toBe(800_000)
            ->and($statement['credits_cents'])->toBe(300_000)
            ->and($statement['closing_balance_cents'])->toBe(500_000)
            ->and(collect($statement['lines'])->pluck('kind')->all())->toBe(['invoice', 'payment']);
    });
});

describe('exporting', function (): void {
    it('gives the office the payables as a spreadsheet', function (): void {
        ($this->bill)()->assertCreated();

        $response = $this->actingAs($this->admin)
            ->get('/api/v1/billing/export?direction=payable')
            ->assertOk();

        $csv = $response->streamedContent();

        expect($csv)->toContain('Northern Mindanao Haulage')
            ->and(substr_count($csv, 'payable'))->toBeGreaterThan(0);
    });
});
