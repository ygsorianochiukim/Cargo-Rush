<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\EmartProduct;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Services\EmartCheckout;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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
            ...$overrides,
        ])->assertCreated()->json('data');

    $this->charge = fn (string $employeeId, array $overrides = []) => $this->actingAs($this->admin)
        ->postJson("/api/v1/employees/{$employeeId}/store-credits", [
            'kind' => 'charge',
            'amount_cents' => 50_000,
            'description' => '3 kg rice',
            'outlet' => 'Mini mart',
            'charged_on' => '2026-09-05',
            ...$overrides,
        ]);

    $this->tab = fn (string $employeeId) => $this->actingAs($this->admin)
        ->getJson("/api/v1/employees/{$employeeId}/store-credits");

    $this->open = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/payroll', [
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-15',
            'pay_date' => '2026-09-15',
            ...$overrides,
        ]);
});

describe('keeping the tab', function (): void {
    it('finds employee balances under Payroll and writes to the existing ledger', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'])->assertCreated();
        $base = '/api/v1/payroll/store-credits/employees';
        $viewOnly = User::factory()->create(['role' => 'hr-officer']);
        $payment = ['kind' => 'payment', 'amount_cents' => 12_345, 'charged_on' => '2026-09-10'];

        $this->actingAs($viewOnly)->getJson($base.'?search=Elena%20Bautista')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $employee['id'])
            ->assertJsonPath('data.0.balance_cents', 50_000)
            ->assertJsonPath('meta.total', 1);
        $this->postJson($base.'/'.$employee['id'], $payment)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'driver']))->getJson($base)->assertForbidden();

        $accountant = User::factory()->create(['role' => 'accountant']);
        $saved = $this->actingAs($accountant)->postJson($base.'/'.$employee['id'], $payment)
            ->assertCreated()->json('data.id');
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 37_655);
        $this->deleteJson('/api/v1/payroll/store-credits/'.$saved)->assertNoContent();
        $this->getJson($base.'/'.$employee['id'])->assertJsonPath('meta.balance_cents', 50_000);
    });

    it('adds a charge and shows the balance behind it', function (): void {
        $employee = ($this->hire)();

        ($this->charge)($employee['id'])->assertCreated();
        ($this->charge)($employee['id'], ['amount_cents' => 30_000, 'description' => '2 tins'])
            ->assertCreated();

        $tab = ($this->tab)($employee['id'])->assertOk();

        expect($tab->json('data'))->toHaveCount(2);
        expect($tab->json('meta.balance_cents'))->toBe(80_000);
    });

    it('takes a cash repayment off the balance', function (): void {
        $employee = ($this->hire)();

        ($this->charge)($employee['id'])->assertCreated();
        ($this->charge)($employee['id'], ['kind' => 'payment', 'amount_cents' => 20_000])
            ->assertCreated();

        expect(($this->tab)($employee['id'])->json('meta.balance_cents'))->toBe(30_000);
    });

    it('never reports a negative balance', function (): void {
        $employee = ($this->hire)();

        ($this->charge)($employee['id'], ['amount_cents' => 10_000])->assertCreated();
        ($this->charge)($employee['id'], ['kind' => 'payment', 'amount_cents' => 25_000])
            ->assertCreated();

        expect(($this->tab)($employee['id'])->json('meta.balance_cents'))->toBe(0);
    });

    it('refuses a row that moves nothing', function (): void {
        $employee = ($this->hire)();

        ($this->charge)($employee['id'], ['amount_cents' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount_cents');
    });

    it('lets the storekeeper remove a line they mis-keyed', function (): void {
        $employee = ($this->hire)();
        $row = ($this->charge)($employee['id'])->assertCreated()->json('data');

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/store-credits/{$row['id']}")
            ->assertNoContent();

        expect(($this->tab)($employee['id'])->json('meta.balance_cents'))->toBe(0);
    });
});

describe('what a payslip takes off the tab', function (): void {
    it('takes the whole balance when it is below half of take-home pay', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['store_deduction_cents'])->toBe(120_000);
        expect($line['deductions_cents'] - 120_000)
            ->toBe($line['sss_cents'] + $line['philhealth_cents'] + $line['pagibig_cents']
                + $line['withholding_tax_cents']);
    });

    it('has no per-person cap: a stray one in the payload is ignored', function (): void {
        $employee = ($this->hire)(['store_deduction_cap_cents' => 50_000]);
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        expect(($this->open)()->json('data.lines.0.store_deduction_cents'))->toBe(120_000);
        expect(($this->tab)($employee['id'])->json('meta'))->not->toHaveKey('cap_cents');
    });

    it('includes charges posted after cutoff through the current Manila day, excluding future charges', function (): void {
        $this->travelTo(Carbon::parse('2026-09-17 16:05:00', 'UTC'));
        $employee = ($this->hire)();

        ($this->charge)($employee['id'], ['charged_on' => '2026-09-18', 'amount_cents' => 90_000])
            ->assertCreated();

        ($this->charge)($employee['id'], ['charged_on' => '2026-09-19', 'amount_cents' => 10_000])->assertCreated();
        $run = ($this->open)()->assertCreated()
            ->assertJsonPath('data.lines.0.store_deduction_cents', 90_000)
            ->assertJsonPath('data.lines.0.store_available_cents', 90_000)->json('data');
        $this->postJson('/api/v1/payroll/'.$run['id'].'/approve')->assertOk()
            ->assertJsonPath('data.lines.0.store_deduction_cents', 90_000);
        expect(StoreCredit::whereNotNull('pay_run_line_id')->sole()->charged_on->toDateString())->toBe('2026-09-18');
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 10_000);
    });

    it('updates drafts after ledger changes, protects reviewed take-home pay and collects only once', function (): void {
        $this->travelTo(Carbon::parse('2026-10-01'));
        $employee = ($this->hire)();
        $first = ($this->open)()->assertCreated()->json('data');
        $second = ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
            ->assertCreated()->json('data');
        $url = '/api/v1/payroll/'.$first['id'];
        $other = '/api/v1/payroll/'.$second['id'];
        ($this->charge)($employee['id'], ['charged_on' => '2026-10-01', 'amount_cents' => 90_000])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 90_000);
        $this->getJson($other)->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 0)
            ->assertJsonPath('data.lines.0.store_reserved_cents', 90_000);
        $this->postJson($url.'/approve', ['expected_net_cents' => $first['net_cents']])->assertConflict();
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 90_000);
        $this->postJson($other.'/approve')->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 0);
        $this->postJson($url.'/approve', ['expected_net_cents' => $first['net_cents'] - 90_000])->assertOk()
            ->assertJsonPath('data.lines.0.store_deduction_cents', 90_000);
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 0);
        ($this->charge)($employee['id'], ['amount_cents' => 5_000])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 90_000);
    });

    it('rechecks a charge that becomes due after a draft was created and cancels deleted charges', function (): void {
        $this->travelTo(Carbon::parse('2026-09-18'));
        $employee = ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');
        $url = '/api/v1/payroll/'.$run['id'];
        $id = ($this->charge)($employee['id'], ['charged_on' => '2026-09-17'])->assertCreated()->json('data.id');
        $this->getJson($url)->assertJsonPath('data.lines.0.store_deduction_cents', 50_000);
        $this->deleteJson('/api/v1/store-credits/'.$id)->assertSuccessful();
        $this->getJson($url)->assertJsonPath('data.lines.0.store_deduction_cents', 0);
        ($this->charge)($employee['id'], ['charged_on' => '2026-09-19'])->assertCreated();
        $this->getJson($url)->assertJsonPath('data.lines.0.store_deduction_cents', 0);
        $this->travelTo(Carbon::parse('2026-09-19'));
        $this->postJson($url.'/approve')->assertOk()->assertJsonPath('data.lines.0.store_deduction_cents', 50_000);
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 0);
    });

    it('never takes more than the payslip can bear', function (): void {
        $employee = ($this->hire)([
            'first_name' => 'Nita',
            'pay_basis' => 'monthly',
            'amount_cents' => 800_000,
        ]);

        ($this->charge)($employee['id'], ['amount_cents' => 5_000_000])->assertCreated();

        $line = ($this->open)()->assertCreated()->json('data.lines');
        $hers = collect($line)->firstWhere('employee_id', $employee['id']);

        $payBeforeStore = $hers['net_cents'] + $hers['store_deduction_cents'];

        expect($hers['store_deduction_cents'])->toBe(intdiv($payBeforeStore, 2))
            ->and($hers['net_cents'])->toBeGreaterThan(0);
    });
});

it('lists available products and checks out barcode-free items by product ID', function (): void {
    $employee = Employee::findOrFail(($this->hire)()['id']);
    $buyer = User::factory()->create(['company_id' => $employee->company_id, 'role' => 'dispatcher']);
    $buyer->forceFill(['portal_access' => ['coop' => true]])->save();
    $employee->update(['user_id' => $buyer->id]);
    config(['emart.payroll_company_ids' => [$employee->company_id]]);
    $products = '/api/v1/emart/products';
    $catalog = '/api/v1/me/emart/products';
    $otherCompany = $this->makeCompany('Private catalog');
    $attributes = ['category' => 'Food', 'price_cents' => 2500, 'stock' => 4, 'active' => true];
    $this->asCompany($otherCompany, fn () => EmartProduct::create([...$attributes, 'name' => 'Rice from another company']));

    $product = $this->actingAs($this->admin)->postJson($products, [...$attributes, 'name' => 'Rice cup'])
        ->assertCreated()->assertJsonPath('data.barcode', null)->json('data.id');
    $second = $this->postJson($products, [...$attributes, 'name' => 'Rice bowl', 'barcode' => '  '])
        ->assertCreated()->assertJsonPath('data.barcode', null)->json('data.id');
    $this->postJson($products, [...$attributes, 'name' => 'Rice discontinued', 'active' => false])->assertCreated();
    $this->postJson($products, [...$attributes, 'name' => 'Rice sold out', 'stock' => 0])->assertCreated();
    $this->postJson($products, [...$attributes, 'name' => 'Coffee', 'barcode' => 'coffee-pack'])->assertCreated();
    $this->patchJson($products.'/'.$second, [...$attributes, 'name' => 'Rice bowl', 'barcode' => 'coffee-pack', 'expected_stock' => 4])
        ->assertUnprocessable()->assertJsonValidationErrors('barcode');
    $this->patchJson($products.'/'.$second, [...$attributes, 'name' => 'Rice bowl', 'barcode' => null, 'expected_stock' => 4])
        ->assertOk()->assertJsonPath('data.barcode', null);

    $this->actingAs($buyer)->getJson($catalog.'?search=rice&per_page=1')->assertOk()
        ->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.id', $second);
    $this->getJson($catalog.'?search=rice&page=2&per_page=1')->assertOk()->assertJsonPath('data.0.id', $product);
    $this->postJson('/api/v1/me/emart/checkout', [
        'checkout_key' => (string) Str::uuid(),
        'authorization_text' => EmartCheckout::AUTHORIZATION,
        'authorized' => true,
        'items' => [
            ['product_id' => $product, 'price_cents' => 2500, 'quantity' => 2],
            ['product_id' => $second, 'price_cents' => 2500, 'quantity' => 1],
        ],
    ])->assertCreated()->assertJsonPath('data.amount_cents', 7500)
        ->assertJsonPath('data.items.0.barcode', null)->assertJsonPath('data.items.1.barcode', null);
    expect(EmartProduct::findOrFail($product)->stock)->toBe(2)
        ->and(EmartProduct::findOrFail($second)->stock)->toBe(3);
});

it('records one authorized mobile purchase and carries excess into the next cutoff', function (): void {
    $this->travelTo(Carbon::parse('2026-09-05 12:00:00', 'Asia/Manila'));
    $employee = Employee::findOrFail(($this->hire)()['id']);
    $buyer = User::create([
        'company_id' => $employee->company_id, 'name' => 'Elena',
        'email' => 'elena-emart@example.test', 'password' => 'password', 'role' => 'dispatcher',
    ]);
    $employee->update(['user_id' => $buyer->id]);
    config(['emart.payroll_company_ids' => []]);
    $products = '/api/v1/emart/products';
    $product = $this->actingAs($this->admin)->postJson($products, [
        'name' => 'Pantry pack', 'category' => 'Food', 'barcode' => '123456789012',
        'price_cents' => 100_000, 'stock' => 15, 'active' => true,
    ])->assertCreated()->json('data');
    $otherCompany = $this->makeCompany('Other eMart Tenant');
    $foreign = $this->asCompany($otherCompany, fn () => EmartProduct::create([
        'name' => 'Hidden pack', 'category' => 'Food', 'barcode' => 'private-product',
        'price_cents' => 1, 'stock' => 1, 'active' => true,
    ]));
    $path = '/api/v1/me/emart';
    $request = [
        'checkout_key' => (string) Str::uuid(),
        'authorization_text' => EmartCheckout::AUTHORIZATION,
        'authorized' => true,
        'items' => [['product_id' => $product['id'], 'price_cents' => 100_000, 'quantity' => 10]],
    ];

    $this->actingAs($buyer)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_access_emart', false);
    $this->getJson($path)->assertForbidden();
    $this->getJson($path.'/products')->assertForbidden();
    $this->getJson($path.'/product?barcode=123456789012')->assertForbidden();
    $this->postJson($path.'/checkout', $request)->assertForbidden();
    $buyer->forceFill(['portal_access' => ['coop' => true]])->save();
    $this->actingAs($buyer->fresh())->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_access_emart', true);
    $this->getJson($products)->assertForbidden();
    $this->getJson($path.'/product?barcode=123456789012')->assertOk()
        ->assertJsonPath('data.barcode', '0123456789012');
    $this->getJson($path.'/product?barcode=private-product')->assertNotFound();
    $this->postJson($path.'/checkout', $request)->assertForbidden();

    config(['emart.payroll_company_ids' => [$employee->company_id]]);
    $this->postJson($path.'/checkout', [...$request, 'authorized' => false])->assertUnprocessable();
    $this->postJson($path.'/checkout', [...$request, 'items' => [
        $request['items'][0], ['product_id' => $foreign->id, 'price_cents' => 1, 'quantity' => 1],
    ]])->assertConflict();
    $this->postJson($path.'/checkout', [...$request, 'items' => [
        [...$request['items'][0], 'price_cents' => 1],
    ]])->assertConflict();
    $receipt = $this->postJson($path.'/checkout', $request)->assertCreated()
        ->assertJsonPath('data.amount_cents', 1_000_000)->json('data');
    $this->postJson($path.'/checkout', $request)->assertOk()->assertJsonPath('data.id', $receipt['id']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.balance_cents', 1_000_000)
        ->assertJsonCount(1, 'data.receipts');
    $this->getJson($path.'/product?barcode=123456789012')->assertOk()->assertJsonPath('data.stock', 5);
    ($this->tab)($employee->id)->assertOk()
        ->assertJsonPath('data.0.emart_receipt.authorized_by', 'Elena')
        ->assertJsonPath('data.0.emart_receipt.authorization', EmartCheckout::AUTHORIZATION);
    $this->actingAs($this->admin)->deleteJson('/api/v1/store-credits/'.$receipt['id'])->assertUnprocessable();

    $run = ($this->open)()->assertCreated()->json('data');
    $line = collect($run['lines'])->firstWhere('employee_id', $employee->id);
    $firstDeduction = $line['store_deduction_cents'];
    expect($firstDeduction)->toBe(intdiv($line['net_cents'] + $firstDeduction, 2))
        ->toBeGreaterThan(0)->toBeLessThan(1_000_000);
    PayRunLine::findOrFail($line['id'])->update([
        'store_deduction_cents' => $firstDeduction + 1,
        'deductions_cents' => $line['deductions_cents'] + 1,
        'net_cents' => $line['net_cents'] - 1,
    ]);
    $this->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();
    $left = 1_000_000 - $firstDeduction;
    ($this->tab)($employee->id)->assertOk()->assertJsonPath('meta.balance_cents', $left);

    $next = ($this->open)([
        'period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30',
    ])->assertCreated()->json('data');
    expect(collect($next['lines'])->firstWhere('employee_id', $employee->id)['store_deduction_cents'])->toBe($left);
    $this->postJson("/api/v1/payroll/{$next['id']}/approve")->assertOk();
    ($this->tab)($employee->id)->assertOk()->assertJsonPath('meta.balance_cents', 0);
});

describe('settling the tab', function (): void {
    it('shows the complete store balance on a crew run with no trip pay', function (): void {
        $employee = Employee::findOrFail(($this->hire)()['id']);
        $driver = Driver::create(['name' => 'Elena Bautista', 'employment' => 'company']);
        $employee->update(['driver_id' => $driver->id]);
        payContract($employee, 'per_trip', 150_000);

        ($this->charge)($employee->id, ['amount_cents' => 300_000])->assertCreated();
        ($this->charge)($employee->id, ['amount_cents' => 22_200, 'charged_on' => '2026-09-16'])->assertCreated();
        $run = ($this->open)(['scope' => 'crew'])->assertCreated()->json('data');
        $runUrl = "/api/v1/payroll/{$run['id']}";

        $this->postJson($runUrl.'/refresh-store-deductions')->assertOk()
            ->assertJsonPath('data.lines.0.gross_cents', 0)
            ->assertJsonPath('data.lines.0.net_cents', 0)
            ->assertJsonPath('data.lines.0.store_deduction_cents', 0)
            ->assertJsonPath('data.lines.0.store_outstanding_cents', 322_200)
            ->assertJsonPath('data.lines.0.store_carry_forward_cents', 322_200);
        $this->postJson($runUrl.'/approve')->assertOk();
        $this->getJson($runUrl)->assertOk()
            ->assertJsonPath('data.lines.0.store_deduction_cents', 0)
            ->assertJsonPath('data.lines.0.store_outstanding_cents', 322_200);
        ($this->tab)($employee->id)->assertJsonCount(2, 'data')->assertJsonPath('meta.balance_cents', 322_200);
    });

    it('refreshes a draft for new charges, keeps payroll edits, and carries the rest to the next cutoff', function (): void {
        $employee = ($this->hire)();
        $run = ($this->open)()->assertCreated()->json('data');
        $runUrl = "/api/v1/payroll/{$run['id']}";
        $lineId = $run['lines'][0]['id'];
        $edited = $this->patchJson($runUrl.'/lines/'.$lineId, ['allowance_cents' => 30_001])
            ->assertOk()->json('data.lines.0');
        $cap = intdiv($edited['net_cents'], 2);
        $charge = $cap + 25_000;
        ($this->charge)($employee['id'], ['amount_cents' => $charge])->assertCreated();
        ($this->charge)($employee['id'], ['amount_cents' => 8_000, 'charged_on' => '2026-09-16'])->assertCreated();

        foreach (range(1, 2) as $_) {
            $this->postJson($runUrl.'/refresh-store-deductions')->assertOk()
                ->assertJsonPath('data.lines.0.id', $lineId)
                ->assertJsonPath('data.lines.0.allowance_cents', 30_001)
                ->assertJsonPath('data.lines.0.store_deduction_cents', $cap)
                ->assertJsonPath('data.lines.0.store_carry_forward_cents', 33_000)
                ->assertJsonPath('data.lines.0.net_cents', $edited['net_cents'] - $cap);
        }

        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', $charge + 8_000);
        $this->postJson($runUrl.'/approve')->assertOk();
        $this->postJson($runUrl.'/refresh-store-deductions')->assertUnprocessable();
        ($this->tab)($employee['id'])->assertJsonPath('meta.balance_cents', 33_000);
        ($this->open)(['period_start' => '2026-09-16', 'period_end' => '2026-09-30', 'pay_date' => '2026-09-30'])
            ->assertCreated()->assertJsonPath('data.lines.0.store_deduction_cents', 33_000);
    });

    it('writes no repayment while the run is a draft', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        ($this->open)()->assertCreated();

        expect(($this->tab)($employee['id'])->json('meta.balance_cents'))->toBe(120_000);
    });

    it('survives the draft being worked out again without double-settling', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');

        $again = $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/rebuild")
            ->assertOk()->json('data');

        expect($again['lines'][0]['store_deduction_cents'])->toBe(120_000);
    });

    it('settles the tab when the run is approved', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/approve")
            ->assertOk();

        $tab = ($this->tab)($employee['id'])->assertOk();

        expect($tab->json('meta.balance_cents'))->toBe(0);
        $payment = collect($tab->json('data'))->firstWhere('kind', 'payment');
        expect($payment['from_payroll'])->toBeTrue();
        expect($payment['amount_cents'])->toBe(120_000);
    });

    it('will not let a payroll repayment be deleted from the tab', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');
        $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();

        $payment = StoreCredit::query()->whereNotNull('pay_run_line_id')->firstOrFail();

        $this->actingAs($this->admin)
            ->deleteJson("/api/v1/store-credits/{$payment->id}")
            ->assertStatus(422);
    });

    it('squares the tab once the payslip that took it is approved', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');
        $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();

        expect(($this->tab)($employee['id'])->json('meta.balance_cents'))->toBe(0);
    });
});

describe('leaving somebody out of a contribution', function (): void {
    it('deducts none of the three from a new hire until they are ticked', function (): void {
        $employee = $this->actingAs($this->admin)->postJson('/api/v1/employees', [
            'first_name' => 'Elena',
            'last_name' => 'Bautista',
            'position' => 'Office Staff',
            'contact' => '0917 555 0199',
            'hired_on' => '2026-01-05',
            'amount_cents' => 3_000_000,
        ])->assertCreated()->json('data');

        expect($employee['sss_enrolled'])->toBeFalse()
            ->and($employee['philhealth_enrolled'])->toBeFalse()
            ->and($employee['pagibig_enrolled'])->toBeFalse();

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['sss_cents'])->toBe(0);
        expect($line['philhealth_cents'])->toBe(0);
        expect($line['pagibig_cents'])->toBe(0);
    });

    it('picks up a contribution ticked after the run was opened, on working it out again', function (): void {
        $employee = ($this->hire)(['sss_enrolled' => false]);

        $run = ($this->open)()->assertCreated()->json('data');
        expect($run['lines'][0]['sss_cents'])->toBe(0);

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/{$employee['id']}", ['sss_enrolled' => true])
            ->assertOk();

        $line = $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/rebuild")
            ->assertOk()
            ->json('data.lines.0');

        expect($line['sss_enrolled'])->toBeTrue()
            ->and($line['sss_cents'])->toBeGreaterThan(0);
    });

    it('deducts all three once they are ticked', function (): void {
        ($this->hire)();

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['sss_cents'])->toBeGreaterThan(0);
        expect($line['philhealth_cents'])->toBeGreaterThan(0);
        expect($line['pagibig_cents'])->toBeGreaterThan(0);
        expect($line['sss_enrolled'])->toBeTrue();
    });

    it('takes nothing for an agency the person is not enrolled with', function (): void {
        ($this->hire)(['sss_enrolled' => false]);

        $line = ($this->open)()->assertCreated()->json('data.lines.0');

        expect($line['sss_cents'])->toBe(0);
        expect($line['philhealth_cents'])->toBeGreaterThan(0);
        expect($line['pagibig_cents'])->toBeGreaterThan(0);
    });

    it('freezes which contributions applied onto the payslip', function (): void {
        $employee = ($this->hire)(['pagibig_enrolled' => false]);

        $line = ($this->open)()->assertCreated()->json('data.lines.0');
        expect($line['pagibig_enrolled'])->toBeFalse();

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/{$employee['id']}", ['pagibig_enrolled' => true])
            ->assertOk();

        expect($this->actingAs($this->admin)->getJson('/api/v1/payroll')
            ->json('data.0.lines.0.pagibig_enrolled'))->toBeFalse();
    });

    it('has no switch for withholding tax', function (): void {
        $employee = ($this->hire)();

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/{$employee['id']}", ['withholding_enrolled' => false])
            ->assertOk();

        expect(Employee::findOrFail($employee['id'])->getAttributes())
            ->not->toHaveKey('withholding_enrolled');
    });
});

describe('putting a run with recoveries into the books', function (): void {
    beforeEach(fn () => $this->fundCashFlow(cashOnHand: 1_500_000));

    it('posts a paid run that has a store deduction on it', function (): void {
        $employee = ($this->hire)();
        ($this->charge)($employee['id'], ['amount_cents' => 120_000])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');
        $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();

        $paid = $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])
            ->assertOk();

        expect($paid->json('data.status'))->toBe('paid');
        expect($paid->json('data.journal_entry_id'))->not->toBeNull();
        expect($paid->json('data.journal_reference'))->not->toBeNull();
    });

    it('posts a paid run that has a pay component deduction on it', function (): void {
        ($this->hire)();

        $component = $this->actingAs($this->admin)->postJson('/api/v1/payroll/components', [
            'name' => 'Uniform',
            'kind' => 'deduction',
            'basis' => 'fixed',
            'amount_cents' => 40_000,
            'schedule' => 'each_run',
        ])->assertCreated()->json('data');

        $employee = Employee::query()->firstOrFail();

        $this->actingAs($this->admin)->postJson('/api/v1/payroll/assignments', [
            'employee_id' => $employee->getKey(),
            'pay_component_id' => $component['id'],
            'effective_from' => '2026-01-01',
        ])->assertCreated();

        $run = ($this->open)()->assertCreated()->json('data');
        $this->actingAs($this->admin)->postJson("/api/v1/payroll/{$run['id']}/approve")->assertOk();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/payroll/{$run['id']}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])
            ->assertOk();
    });
});
