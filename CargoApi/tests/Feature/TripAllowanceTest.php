<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Trip\Models\Trip;
use Database\Seeders\NavigationSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    zoneCard();

    $this->seed(NavigationSeeder::class);

    $this->admin = User::factory()->create(['role' => Role::Administrator]);

    $this->book = fn (array $overrides = []) => $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        'origin' => 'Cagayan de Oro',
        'destination' => 'Iligan',
        'cargo' => 'Dry goods',
        'weight_kg' => 500,
        'distance_total_m' => 34_000,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
        ...$overrides,
    ]);
});

it('books a trip without any allowance', function (): void {
    ($this->book)()
        ->assertCreated()
        ->assertJsonPath('data.driver_allowance_cents', null)
        ->assertJsonPath('data.helper_allowance_cents', null);
});

it('keeps the driver and helper allowances typed on the trip', function (): void {
    $trip = ($this->book)(['driver_allowance_cents' => 50_000, 'helper_allowance_cents' => 30_000])
        ->assertCreated()
        ->assertJsonPath('data.driver_allowance_cents', 50_000)
        ->assertJsonPath('data.helper_allowance_cents', 30_000)
        ->json('data');

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/trips/{$trip['id']}", ['driver_allowance_cents' => 60_000, 'helper_allowance_cents' => null])
        ->assertOk()
        ->assertJsonPath('data.driver_allowance_cents', 60_000)
        ->assertJsonPath('data.helper_allowance_cents', null);
});

it('refuses a negative allowance', function (): void {
    ($this->book)(['driver_allowance_cents' => -1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('driver_allowance_cents');
});

it('deducts all trip allowances from cash on hand and adjusts them exactly once', function (): void {
    $account = ['company_id' => $this->company->id, 'checking_balance_cents' => 500_000, 'savings_balance_cents' => 800_000];
    DB::table('company_cash_flow_accounts')->insert([...$account, 'cash_on_hand_cents' => 300_000]);
    $id = ($this->book)(['status' => 'scheduled', 'driver_allowance_cents' => 50_000, 'helper_allowance_cents' => 30_000])
        ->assertCreated()->json('data.id');
    $url = "/api/v1/trips/{$id}";
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, 'cash_on_hand_cents' => 220_000]);

    $this->patchJson($url, ['allowance_cents' => 90_000])->assertOk();
    $this->patchJson($url, ['allowance_cents' => 90_000])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, 'cash_on_hand_cents' => 210_000]);
    $this->patchJson($url, ['status' => 'cancelled'])->assertOk();
    $this->patchJson($url, ['status' => 'cancelled'])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, 'cash_on_hand_cents' => 300_000]);
    $this->patchJson($url, ['status' => 'scheduled'])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, 'cash_on_hand_cents' => 210_000]);
    $this->deleteJson($url)->assertNoContent();
    $this->assertDatabaseHas('company_cash_flow_accounts', [...$account, 'cash_on_hand_cents' => 300_000]);

    $movements = DB::table('company_cash_flow_movements')->where('company_id', $this->company->id)
        ->where('kind', 'trip_allowance')->where('reference', 'like', $id.'-%')->orderBy('id');
    expect($movements->pluck('cash_on_hand_cents')->map(static fn ($value): int => (int) $value)->all())
        ->toBe([-80_000, -10_000, 90_000, -90_000, 90_000]);
});

it('waits for pending requests to be booked and skips backfilling older trips on ordinary edits', function (): void {
    $pending = ($this->book)(['status' => 'pending', 'allowance_cents' => 25_000])
        ->assertCreated()->json('data.id');
    $this->assertDatabaseMissing('company_cash_flow_movements', ['kind' => 'trip_allowance']);
    $this->patchJson("/api/v1/trips/{$pending}", ['status' => 'scheduled'])->assertUnprocessable();
    $this->assertDatabaseHas('trips', ['id' => $pending, 'status' => 'pending']);
    $this->assertDatabaseMissing('company_cash_flow_movements', ['kind' => 'trip_allowance']);
    $this->fundCashFlow(cashOnHand: 25_000);
    $this->patchJson("/api/v1/trips/{$pending}", ['status' => 'scheduled'])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_movements', [
        'kind' => 'trip_allowance', 'reference' => $pending.'-1', 'cash_on_hand_cents' => -25_000,
    ]);

    $older = Trip::query()->findOrFail($pending)->replicate(['reference', 'reference_seq']);
    $older->saveOrFail();
    $this->patchJson("/api/v1/trips/{$older->id}", ['weight_kg' => 600])->assertOk();
    $this->assertDatabaseMissing('company_cash_flow_movements', ['kind' => 'trip_allowance', 'reference' => $older->id.'-1']);
});
