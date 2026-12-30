<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\BillingSheet;
use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Delivery\Services\TripCostPostingService;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;

beforeEach(function (): void {
    $this->fundCashFlow(cashOnHand: 100_000);
    $this->seed(NavigationSeeder::class);
    $this->seed(FleetSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->driver = Driver::where('name', 'Marco Reyes')->firstOrFail();
    $this->vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();
    $this->customer = Customer::firstOrFail();

    $this->enter = fn (array $overrides = []) => $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        'origin' => 'Cagayan de Oro',
        'destination' => 'Iligan',
        'cargo' => 'Assorted retail',
        'weight_kg' => 2400,
        'price_cents' => 500_000,
        'customer_id' => $this->customer->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'scheduled_at' => '2026-06-10 08:00:00',
        'delivered_at' => '2026-06-10 15:30:00',
        'status' => StatusValue::Delivered->value,
        ...$overrides,
    ])->assertCreated()->json('data.id');

    $this->sheet = fn (string $tripId): LedgerEntry => LedgerEntry::query()->where('trip_id', $tripId)->firstOrFail();

    $this->lines = fn () => collect(
        $this->actingAs($this->admin)
            ->getJson('/api/v1/finance/expense-lines?from=2026-06-01&to=2026-06-30')
            ->assertOk()
            ->json('data.lines'),
    )->where('source', 'trip')->values();
});

it('puts a delivered trip\'s allowances on the expenses', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 50_000, 'helper_allowance_cents' => 30_000]);

    expect(($this->sheet)($id)->allowance_cents)->toBe(80_000);

    $lines = ($this->lines)();

    expect($lines->pluck('amount_cents', 'kind')->all())
        ->toBe(['Driver allowance' => 50_000, 'Helper allowance' => 30_000])
        ->and($lines->first()['date'])->toBe('2026-06-10');
});

it('records fuel through the original endpoint without posting it to expenses', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/delivery-logs/{$log->id}/fuel", ['fuel_litres' => 40, 'fuel_cost_cents' => 240_000])
        ->assertOk();

    expect(($this->sheet)($id)->fuel_cents)->toBe(0)
        ->and(($this->lines)())->toBeEmpty();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/delivery-logs/{$log->id}/fuel", ['fuel_litres' => 40, 'fuel_cost_cents' => 200_000])
        ->assertOk();

    $this->getJson("/api/v1/delivery-logs/{$log->id}/fuel-entries")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.amount_cents', 200_000);
    expect(($this->sheet)($id)->fuel_cents)->toBe(0)
        ->and(($this->lines)())->toBeEmpty();
});

it('keeps both company- and owner-paid trip fuel in history without posting either', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();
    $invoice = Invoice::where('trip_id', $id)->firstOrFail();
    $billing = "/api/v1/billing/{$invoice->id}";
    $history = "/api/v1/delivery-logs/{$log->id}/fuel-entries";
    $cash = PaymentSource::query()->where('kind', 'cash')->firstOrFail();
    $companyFill = [
        'filled_on' => '2026-06-10', 'litres' => 30, 'amount_cents' => 180_000,
        'paid_by_owner' => false, 'payment_source_id' => $cash->id,
    ];
    $this->actingAs($this->admin)->postJson($history, $companyFill)->assertCreated();

    $ownerFill = [
        'filled_on' => '2026-06-09', 'litres' => 20, 'amount_cents' => 120_000,
        'paid_by_owner' => true, 'note' => 'Filled by the truck owner',
    ];
    $this->postJson($history, [...$ownerFill, 'payment_source_id' => $cash->id])
        ->assertUnprocessable()->assertJsonValidationErrors('payment_source_id');
    $this->postJson($history, $ownerFill)->assertCreated()
        ->assertJsonPath('data.fuel_paid_by_owner', true)
        ->assertJsonPath('data.fuel_cost_cents', null)
        ->assertJsonPath('data.fuel_litres', 50);

    $entries = $this->getJson($history)->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($entries[0])->toMatchArray(['paid_by_owner' => false, 'amount_cents' => 180_000, 'payment_source_id' => $cash->id])
        ->and($entries[1])->toMatchArray(['paid_by_owner' => true, 'amount_cents' => 120_000, 'payment_source_id' => null])
        ->and(($this->sheet)($id)->fuel_cents)->toBe(0)
        ->and(($this->lines)())->toBeEmpty();
    $this->getJson("/api/v1/trips/{$id}/costs")->assertOk()->assertJsonPath('data.costs_cents', 0);
    $this->getJson('/api/v1/fuel/budget?date=2026-06-10')->assertOk()
        ->assertJsonPath('data.trip_fuel_today_cents', 0);
    $this->getJson('/api/v1/fuel/trips')->assertOk()
        ->assertJsonPath('data.0.fuel_paid_by_owner', true)
        ->assertJsonPath('data.0.recorded_amount_cents', 300_000)
        ->assertJsonPath('data.0.amount_cents', 0);
    $sources = collect($this->getJson('/api/v1/payment-sources')->assertOk()->json('data'));
    expect($sources->firstWhere('id', $cash->id)['fuel_spend_cents'])->toBe(0);
    $this->getJson($billing)->assertOk()
        ->assertJsonPath('data.trip_fuel_paid_by_owner', true)
        ->assertJsonPath('data.amount_cents', $invoice->amount_cents);
    $this->getJson("{$billing}/document")->assertOk()->assertJsonPath('data.lines.0.fuel_paid_by_owner', true);
    expect(app(BillingSheet::class)->html(Invoice::whereKey($invoice->id)->get()))
        ->toMatch('/<td\b[^>]*>\d+ CBM<\/td>/')
        ->not->toContain('KFuel paid by owner');

    $this->patchJson("{$history}/{$entries[0]['id']}", [...$companyFill, 'amount_cents' => 160_000])
        ->assertOk()->assertJsonPath('data.fuel_cost_cents', null);
    $this->patchJson("/api/v1/trips/{$id}", ['driver_allowance_cents' => 10_000])->assertOk();
    $this->getJson($history)->assertOk()->assertJsonPath('data.0.amount_cents', 160_000);

    expect(($this->sheet)($id)->fuel_cents)->toBe(0)
        ->and(($this->lines)()->pluck('amount_cents', 'kind')->all())->toBe(['Driver allowance' => 10_000]);
});

it('keeps earlier expenses and their fuel details when a trip gets another history entry', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();
    $cash = PaymentSource::query()->where('kind', 'cash')->firstOrFail();
    $log->update(['fuel_litres' => 30, 'fuel_cost_cents' => 180_000, 'payment_source_id' => $cash->id]);
    app(TripCostPostingService::class)->sync($log);

    $history = "/api/v1/delivery-logs/{$log->id}/fuel-entries";
    $fill = ['filled_on' => '2026-06-09', 'litres' => 10, 'amount_cents' => 60_000, 'paid_by_owner' => false];
    $this->postJson($history, $fill)->assertCreated()->assertJsonPath('data.fuel_litres', 40);
    $entries = $this->getJson($history)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.recorded_as_expense', true)->assertJsonPath('data.0.amount_cents', 180_000)->json('data');
    $this->patchJson("{$history}/{$entries[0]['id']}", $fill)->assertConflict();
    expect(($this->sheet)($id)->fuel_cents)->toBe(180_000)
        ->and(($this->lines)()->sum('amount_cents'))->toBe(180_000);
    $sources = collect($this->getJson('/api/v1/payment-sources')->assertOk()->json('data'));
    expect($sources->firstWhere('id', $cash->id)['fuel_spend_cents'])->toBe(180_000);
});

it('posts one allowance and separate salaries once and reverses them when the trip is cancelled', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 10_000, 'helper_allowance_cents' => 5_000]);

    $this->getJson("/api/v1/trips/{$id}")->assertOk()->assertJsonPath('data.allowance_cents', 15_000);
    $this->patchJson("/api/v1/trips/{$id}", [
        'allowance_cents' => 20_000, 'driver_salary_cents' => 50_000, 'helper_salary_cents' => 30_000,
    ])->assertOk()->assertJsonPath('data.allowance_cents', 20_000);

    $sheet = ($this->sheet)($id);
    expect($sheet->allowance_cents)->toBe(20_000)
        ->and($sheet->driver_salary_cents)->toBe(50_000)
        ->and($sheet->helper_salary_cents)->toBe(30_000);

    $lines = collect($this->getJson('/api/v1/finance/expense-lines?from=2026-06-01&to=2026-06-30')
        ->assertOk()->json('data.lines'));
    expect($lines->whereIn('kind', ['Driver salary', 'Helper salary', 'Allowance'])->sum('amount_cents'))->toBe(100_000)
        ->and(($this->lines)()->pluck('amount_cents', 'kind')->all())
        ->toBe(['Allowance' => 20_000, 'Driver salary' => 50_000, 'Helper salary' => 30_000]);

    $this->patchJson("/api/v1/ledger/{$sheet->id}", ['driver_salary_cents' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('driver_salary_cents');
    $this->patchJson("/api/v1/ledger/{$sheet->id}", ['helpers' => []])->assertOk()
        ->assertJsonPath('data.helper_salary_cents', 30_000);

    $this->patchJson("/api/v1/trips/{$id}", ['status' => StatusValue::Cancelled->value])->assertOk();
    expect($sheet->refresh()->allowance_cents)->toBe(0)
        ->and($sheet->driver_salary_cents)->toBe(0)
        ->and($sheet->helper_salary_cents)->toBe(0);
});

it('lists only the posted allowance when fuel is recorded in history', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 50_000]);
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/delivery-logs/{$log->id}/fuel", ['fuel_cost_cents' => 100_000, 'fuel_litres' => null])
        ->assertOk();

    $all = collect($this->actingAs($this->admin)
        ->getJson('/api/v1/finance/expense-lines?from=2026-06-01&to=2026-06-30')
        ->json('data.lines'));

    expect($all->whereIn('kind', ['Fuel', 'Allowance', 'Driver allowance'])->sum('amount_cents'))->toBe(50_000);
});

it('follows a change to the allowance on a delivered trip', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 50_000]);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/trips/{$id}", ['driver_allowance_cents' => 70_000])
        ->assertOk();

    expect(($this->sheet)($id)->allowance_cents)->toBe(70_000)
        ->and(($this->lines)()->sum('amount_cents'))->toBe(70_000);
});

it('takes the costs back off when the trip is reopened', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 50_000]);
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $log->update(['fuel_cost_cents' => 100_000]);
    app(TripCostPostingService::class)->sync($log);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/trips/{$id}", ['status' => StatusValue::Cancelled->value])
        ->assertOk();

    $sheet = ($this->sheet)($id);

    expect($sheet->allowance_cents)->toBe(0)
        ->and($sheet->fuel_cents)->toBe(0)
        ->and(($this->lines)())->toHaveCount(0)
        ->and($log->refresh()->posted_truck_id)->toBeNull();
});

it('keeps the sheet from overwriting allowances that came from a trip', function (): void {
    $id = ($this->enter)(['driver_allowance_cents' => 50_000]);
    $sheet = ($this->sheet)($id);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/ledger/{$sheet->id}", ['allowance_cents' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('allowance_cents');
});

it('posts the costs of trips delivered before posting existed', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $log->forceFill(['fuel_cost_cents' => 90_000])->saveQuietly();
    Trip::whereKey($id)->update(['driver_allowance_cents' => 40_000]);

    expect(($this->sheet)($id)->fuel_cents)->toBe(0);

    (require database_path('migrations/2026_10_16_000400_post_existing_trip_costs.php'))->up();

    $sheet = ($this->sheet)($id);

    expect($sheet->fuel_cents)->toBe(90_000)
        ->and($sheet->allowance_cents)->toBe(40_000)
        ->and(($this->lines)()->sum('amount_cents'))->toBe(130_000);
});

it('lists fuel encoded after trips on fuel monitoring', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/delivery-logs/{$log->id}/fuel", ['fuel_litres' => 35.5, 'fuel_cost_cents' => 210_000])
        ->assertOk();

    $this->actingAs($this->admin)->getJson('/api/v1/fuel/trips')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.trip_id', $id)
        ->assertJsonPath('data.0.vehicle_plate', 'NCR 4412')
        ->assertJsonPath('data.0.litres', 35.5)
        ->assertJsonPath('data.0.recorded_amount_cents', 210_000)
        ->assertJsonPath('data.0.amount_cents', 0)
        ->assertJsonPath('data.0.posted_on', null);
});

it('keeps history-only trip fuel out of the day\'s fuel spend', function (): void {
    $id = ($this->enter)();
    $log = DeliveryLog::where('trip_id', $id)->firstOrFail();

    $before = $this->actingAs($this->admin)->getJson('/api/v1/fuel/budget?date=2026-06-10')->json('data.spent_today_cents');

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/delivery-logs/{$log->id}/fuel", ['fuel_litres' => null, 'fuel_cost_cents' => 210_000])
        ->assertOk();

    $this->actingAs($this->admin)->getJson('/api/v1/fuel/budget?date=2026-06-10')
        ->assertOk()
        ->assertJsonPath('data.spent_today_cents', $before)
        ->assertJsonPath('data.trip_fuel_today_cents', 0)
        ->assertJsonPath('data.trip_fuel_month_cents', 0);
});
