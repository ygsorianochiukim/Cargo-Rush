<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Delivery\Services\TripCostPostingService;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Jobs\SendOwnerDocument;
use App\Domain\Finance\Mail\OwnerDocument;
use App\Domain\Finance\Services\FinanceCalendar;
use App\Domain\Finance\Services\FinanceQueue;
use App\Domain\Finance\Services\OwnerBillingStatement;
use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Finance\Services\RentalSettlementPdf;
use App\Domain\Fuel\Models\FuelRecord;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Trucker\Services\WalletService;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->fundCashFlow(checking: 10_000_000);
    $this->seed(NavigationSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(FleetSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->customer = Customer::query()->firstOrFail();
    $this->driver = Driver::query()->firstOrFail();

    $this->calendar = app(OwnerPayablesService::class)->calendar();
    $this->closed = $this->calendar->justClosed();
    $this->previous = $this->calendar->justClosed($this->closed->start);

    $this->owner = Trucker::factory()->approved()->create(['name' => 'Jun Abad', 'licence_no' => null]);

    $this->truck = Vehicle::create([
        'plate' => 'SUB-1', 'model' => 'Hino', 'registration_no' => 'R9',
        'capacity_kg' => 15_000, 'status' => StatusValue::Available->value,
        'arrangement' => VehicleArrangement::SubContracted->value,
        'share_bp' => 1200, 'owner_trucker_id' => $this->owner->getKey(),
    ]);

    $this->haul = function (int $priceCents, Carbon $on, ?Vehicle $vehicle = null, int $driverAllowance = 0, int $helperAllowance = 0, int $utcHour = 14): Trip {
        $this->travelTo($on->copy()->setTime($utcHour, 0));

        $trip = Trip::create([
            'customer_id' => $this->customer->getKey(),
            'origin' => 'Iponan',
            'destination' => 'Bukidnon',
            'cargo' => 'Rice',
            'weight_kg' => 10_000,
            'status' => StatusValue::Assigned->value,
            'scheduled_at' => now()->addHour(),
            'price_cents' => $priceCents,
            'currency' => 'PHP',
            'vehicle_id' => ($vehicle ?? $this->truck)->getKey(),
            'driver_id' => $this->driver->getKey(),
            'driver_allowance_cents' => $driverAllowance,
            'helper_allowance_cents' => $helperAllowance,
        ]);

        $this->passPreTripCheck($trip->getKey());

        $this->actingAs($this->admin)
            ->postJson("/api/v1/trips/{$trip->id}/complete", ['receiver_name' => 'Mrs Uy'])
            ->assertOk();

        $this->travelBack();

        return $trip->refresh();
    };

    $this->fuelOnRun = function (Trip $trip, int $cents): void {
        $log = DeliveryLog::where('trip_id', $trip->getKey())->firstOrFail();

        $log->update(['fuel_litres' => 40, 'fuel_cost_cents' => $cents]);
        app(TripCostPostingService::class)->sync($log);
    };

    $this->fill = function (int $cents, Carbon $on, ?Vehicle $vehicle = null): void {
        $this->actingAs($this->admin)->postJson('/api/v1/fuel', [
            'vehicle_id' => ($vehicle ?? $this->truck)->getKey(),
            'litres' => 20,
            'amount_cents' => $cents,
            'odometer_km' => 120_000,
            'receipt_no' => 'OR-'.$on->format('md'),
            'logged_at' => $on->copy()->setTime(9, 0)->toIso8601String(),
            'status' => StatusValue::Active->value,
        ])->assertCreated();
    };

    $this->service = function (int $cents, Carbon $on, ?Vehicle $vehicle = null): void {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/vehicles/'.($vehicle ?? $this->truck)->getKey().'/maintenance', [
                'kind' => 'Brake pads',
                'due_at' => $on->toDateString(),
                'status' => StatusValue::Delivered->value,
                'cost_cents' => $cents,
                'completed_on' => $on->toDateString(),
                'reference' => 'JO-'.$on->format('md'),
            ])
            ->assertCreated();
    };

    $this->payables = fn () => $this->actingAs($this->admin)->getJson('/api/v1/finance/payables');

    $this->group = fn (array $body, string $key): array => collect($body['groups'])->firstWhere('key', $key);

    $this->settle = fn (array $body = []) => $this->actingAs($this->admin)
        ->postJson("/api/v1/finance/payables/owners/{$this->owner->id}/settle", [
            'start' => $this->closed->start->toDateString(),
            'end' => $this->closed->end->toDateString(),
            'funding_source' => 'checking', 'budget_subcategory' => 'Operational',
            ...$body,
        ]);

    $this->statement = fn () => $this->actingAs($this->admin)
        ->getJson('/api/v1/finance/payables/owners?'.http_build_query([
            'from' => $this->previous->start->toDateString(),
            'to' => now()->toDateString(),
            'trucker' => $this->owner->getKey(),
        ]))
        ->assertOk()
        ->json('data');

    $this->history = fn () => $this->actingAs($this->admin)
        ->getJson("/api/v1/finance/payables/owners/{$this->owner->id}/history")
        ->assertOk()
        ->json('data');

    $this->cutoff = fn (array $statement, string $start): array => collect($statement['owners'][0]['cutoffs'])
        ->firstWhere('start', $start);
});

it('targets separate Discord truck cards to the same owner payout and closes them together', function (): void {
    $another = Vehicle::create([
        'plate' => 'SUB-2', 'model' => 'Hino', 'registration_no' => 'R22',
        'capacity_kg' => 15000, 'status' => StatusValue::Available->value,
        'arrangement' => VehicleArrangement::SubContracted->value,
        'share_bp' => 1200, 'owner_trucker_id' => $this->owner->getKey(),
    ]);
    ($this->haul)(200_000, Carbon::parse('2026-12-05'));
    ($this->haul)(500_000, Carbon::parse('2026-12-06'));
    ($this->haul)(100_000, Carbon::parse('2026-12-07'), $another);
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00'));
    $assistant = app(AssistantService::class);
    $identity = ['channel_id' => '111111111111111111', 'discord_user_id' => '222222222222222222'];
    $assistant->update(['enabled' => true, 'discord_budget_channel_id' => $identity['channel_id'], 'discord_finance_actions' => true]);
    $this->admin->forceFill(['discord_budget_user_id' => $identity['discord_user_id']])->save();
    $token = $assistant->issueToken();
    $base = '/api/v1/assistant/finance-actions';
    $this->app['auth']->forgetGuards();
    $url = $base.'?channel_id='.$identity['channel_id'];
    $cards = $this->withToken($token)->getJson($url)->assertOk()->assertJsonCount(2, 'data.truck_cards')->json('data.truck_cards');
    expect(array_column($cards, 'plate'))->toBe(['SUB-1', 'SUB-2'])
        ->and(array_column($cards, 'truck_cents'))->toBe([440000, 88000])
        ->and(array_column($cards, 'payment_cents'))->toBe([528000, 528000])
        ->and($cards[0]['key'])->not->toBe($cards[1]['key']);
    $review = [...$identity, 'truck_key' => $cards[1]['key'], 'version' => $cards[1]['version']];
    $this->postJson($base.'/review', [...$review, 'index' => 0])->assertUnprocessable();
    $this->postJson($base.'/review', [...$review, 'version' => str_repeat('a', 24)])->assertConflict();
    $approval = $this->postJson($base.'/review', $review)->assertOk()
        ->assertJsonPath('data.bill.trucks.1.net_cents', 88000)->assertJsonPath('data.bill.amount_cents', 528000)->json('data.token');
    $payment = [...$identity, 'token' => $approval, 'amount_cents' => 88000, 'funding_source' => 'checking',
        'budget_subcategory' => 'Operational', 'reference' => 'TX-2'];
    $this->postJson($base.'/settle', $payment)->assertConflict();
    $this->postJson($base.'/settle', [...$payment, 'amount_cents' => 528000])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.truck_cards');
    $this->postJson($base.'/review', [...$review, 'truck_key' => $cards[0]['key']])->assertConflict();
});

it('records an owner transfer from a reviewed Discord cutoff only once and keeps it in transit', function (): void {
    ($this->haul)(500_000, Carbon::parse('2026-12-06'));
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00'));
    $assistant = app(AssistantService::class);
    $identity = ['channel_id' => '111111111111111111', 'discord_user_id' => '222222222222222222'];
    $assistant->update(['enabled' => true, 'discord_budget_channel_id' => $identity['channel_id'], 'discord_finance_actions' => true]);
    $this->admin->forceFill(['discord_budget_user_id' => $identity['discord_user_id']])->save();
    $token = $assistant->issueToken();
    $base = '/api/v1/assistant/finance-actions';
    $this->app['auth']->forgetGuards();
    $review = $this->withToken($token)->postJson($base.'/review', [...$identity, 'index' => 0])->assertOk()
        ->assertJsonPath('data.bill.period_start', '2026-12-06')->assertJsonPath('data.bill.amount_cents', 440000)
        ->assertJsonPath('data.bill.due_on', '2027-01-09')->json('data.token');
    $payment = [...$identity, 'token' => $review, 'amount_cents' => 440000, 'funding_source' => 'checking', 'budget_subcategory' => 'Operational'];
    $this->postJson($base.'/settle', $payment)->assertUnprocessable();
    $this->postJson($base.'/settle', [...$payment, 'reference' => 'TX-1'])->assertOk()->assertJsonPath('data.owner_transfer', true);
    $this->postJson($base.'/settle', [...$payment, 'reference' => 'TX-1'])->assertConflict();
    $this->postJson($base.'/review', [...$identity, 'index' => 0])->assertOk()->assertJsonPath('data.count', 0);
    $this->assertDatabaseHas('trucker_wallet_entries', ['reference' => 'TX-1', 'status' => 'pending', 'amount_cents' => -440000]);
    $this->assertDatabaseHas('company_cash_flow_movements', ['kind' => 'owner_payout', 'checking_balance_cents' => -440000, 'recorded_by' => $this->admin->id]);
});

it('groups new and existing unpaid owner runs by stored delivery day at the cutoff', function (): void {
    $date = Carbon::parse('2026-12-15', 'UTC');
    $early = ($this->haul)(100_000, $date, utcHour: 20);
    $late = ($this->haul)(591_600, $date->copy()->addDay(), driverAllowance: 50_000, utcHour: 7);
    $entry = WalletEntry::where('trip_id', $late->id)->where('kind', 'earning')->sole();
    expect($entry->occurred_on->toDateString())->toBe('2026-12-16');

    $entry->update(['occurred_on' => '2026-12-15']);
    $log = $late->deliveryLog;
    $log->update(['delivered_at' => $date->copy()->setTime(21, 0)]);
    app(TripCostPostingService::class)->sync($log);
    $log->update(['delivered_at' => $date->copy()->addDay()->setTime(7, 0)]);
    $migration = require database_path('migrations/2026_12_19_000700_align_unsettled_owner_earnings_with_delivery_dates.php');
    $migration->up();
    $costMigration = require database_path('migrations/2026_12_19_000800_align_unpaid_owner_trip_costs_with_billing_cutoff.php');
    $costMigration->up();
    $costMigration->up();

    $statement = $this->actingAs($this->admin)
        ->getJson('/api/v1/finance/payables/owners?from=2026-12-06&to=2026-12-25&trucker='.$this->owner->id)
        ->assertOk()->json('data');
    $first = ($this->cutoff)($statement, '2026-12-06');
    $second = ($this->cutoff)($statement, '2026-12-16');
    expect(array_column($first['runs'], 'trip_id'))->toBe([$early->id])
        ->and($second['end'])->toBe('2026-12-25')
        ->and(array_column($second['runs'], 'trip_id'))->toBe([$late->id])
        ->and($second['runs'][0]['on'])->toBe('2026-12-16')
        ->and($second['runs'][0]['share_cents'])->toBe(520_608)
        ->and($first['allowance_cents'])->toBe(0)
        ->and($second['allowance_cents'])->toBe(50_000)
        ->and(app(OwnerBillingStatement::class)->data($statement['owners'][0], $second)['rows']->sole()['run_net_cents'])
        ->toBe($second['net_cents']);
});

it('starts the Owners app with the December 6–15 cutoff and preserves earlier runs in the back office', function (): void {
    $before = ($this->haul)(100_000, Carbon::parse('2026-12-05'));
    $firstDay = ($this->haul)(500_000, Carbon::parse('2026-12-06'));
    $lastDay = ($this->haul)(200_000, Carbon::parse('2026-12-15'));
    $this->travelTo(Carbon::parse('2026-12-21 09:00:00'));

    $report = $this->actingAs($this->admin)
        ->getJson('/api/v1/finance/payables/owners?from=2026-12-05&to=2026-12-21&trucker='.$this->owner->id)
        ->assertOk()->json('data');
    $previous = ($this->cutoff)($report, '2026-11-26');
    expect($previous['end'])->toBe('2026-12-05')
        ->and(array_column($previous['runs'], 'trip_id'))->toBe([$before->id]);

    $calendar = app(FinanceCalendar::class)->lines($this->company, '2026-12-21');
    expect($calendar[0])->toContain('6–15 Dec 2026', 'billing 9 Jan 2027', 'PHP 6,160.00');
    expect(implode("\n", $calendar))->not->toContain('26 Nov–5 Dec');
    $queue = app(FinanceQueue::class);
    expect(array_column($queue->summary(forDiscord: true), 'label'))->not->toContain('Earlier owner balances');
    expect(array_column($queue->summary($this->admin), 'label'))->toContain('Earlier owner balances');

    $url = '/api/v1/finance/payables/trucks?basis=subcontracted';
    foreach ([$url, $url.'&date=2026-12-05'] as $request) {
        $this->getJson($request)->assertOk()
            ->assertJsonPath('data.minimum', '2026-12-06')
            ->assertJsonPath('data.start', '2026-12-06')->assertJsonPath('data.end', '2026-12-15')
            ->assertJsonPath('data.previous', null)->assertJsonPath('data.next', '2026-12-16')
            ->assertJsonPath('data.billing_on', '2027-01-09')
            ->assertJsonPath('data.owner_payments.0.net_cents', 616_000);
    }

    $login = User::factory()->create(['role' => Role::Trucker]);
    $this->owner->update(['user_id' => $login->id]);
    $this->actingAs($login)->getJson('/api/v1/owners/me/statement')->assertOk()
        ->assertJsonPath('data.from', '2026-12-06')->assertJsonCount(2, 'data.cutoffs')
        ->assertJsonPath('data.cutoffs.1.start', '2026-12-06')->assertJsonPath('data.cutoffs.1.end', '2026-12-15')
        ->assertJsonPath('data.cutoffs.1.due_on', '2027-01-09')->assertJsonPath('data.cutoffs.1.runs_count', 2)
        ->assertJsonPath('data.unpaid_cents', 616_000);
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-06&cutoff_end=2026-12-15')->assertOk()
        ->assertJsonPath('data.cutoff.previous', null)->assertJsonPath('data.cutoff.next', '2026-12-16')
        ->assertJsonPath('data.trips.0.id', $lastDay->id)->assertJsonPath('data.trips.1.id', $firstDay->id);
    $this->get('/api/v1/owners/me/statement.pdf?from=2026-12-06&to=2026-12-15')->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

it('advances subcontracted payables with the billing schedule after the first cutoff', function (): void {
    $this->travelTo(Carbon::parse('2027-01-19 09:00:00'));
    $url = '/api/v1/finance/payables/trucks?basis=subcontracted';
    $this->actingAs($this->admin)->getJson($url)->assertOk()
        ->assertJsonPath('data.start', '2026-12-16')->assertJsonPath('data.end', '2026-12-25')
        ->assertJsonPath('data.previous', '2026-12-15')->assertJsonPath('data.next', '2026-12-26');
    $this->getJson($url.'&date=2026-12-26')->assertOk()
        ->assertJsonPath('data.start', '2026-12-26')->assertJsonPath('data.end', '2027-01-05')
        ->assertJsonPath('data.next', '2027-01-06');
});

it('shows signed-in truck owners only their own cutoffs and lets them download a statement', function (): void {
    $this->getJson('/api/v1/owners/me/statement')->assertUnauthorized();
    app(Tenant::class)->set($this->company);

    ($this->haul)(500_000, $this->closed->start->copy()->addDay());
    $login = User::factory()->create(['role' => Role::Trucker]);
    $this->owner->update(['user_id' => $login->id]);
    $other = Trucker::factory()->approved()->create();
    Vehicle::create([
        'plate' => 'OTHER-1', 'model' => 'Isuzu', 'registration_no' => 'OTHER-1',
        'capacity_kg' => 8_000, 'arrangement' => VehicleArrangement::SubContracted->value,
        'owner_trucker_id' => $other->id, 'share_bp' => 1200,
    ]);

    $url = '/api/v1/owners/me/statement';
    $this->actingAs(User::factory()->create(['role' => Role::Trucker]))->getJson($url)->assertForbidden();
    $response = $this->actingAs($login)->getJson("{$url}?trucker={$other->id}")->assertOk()
        ->assertJsonPath('data.name', 'Jun Abad')
        ->assertJsonCount(1, 'data.trucks')->assertJsonPath('data.trucks.0.plate', 'SUB-1')
        ->assertJsonMissing(['plate' => 'OTHER-1']);
    $start = $this->closed->start->toDateString();
    $end = $this->closed->end->toDateString();
    expect(collect($response->json('data.cutoffs'))->firstWhere('start', $start)['net_cents'])->toBe(440_000);
    $this->get("{$url}.pdf?from={$start}&to={$end}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('signs a truck owner into the mobile app with a revocable device token', function (): void {
    $owner = User::factory()->create(['role' => Role::Trucker]);
    $this->owner->update(['user_id' => $owner->id]);

    $token = $this->postJson('/api/v1/login', [
        'email' => $owner->email, 'password' => 'password', 'device_name' => 'Cargo Rush Owners test',
    ])->assertCreated()->json('meta.token');

    $this->withToken($token)->getJson('/api/v1/owners/me/statement')->assertOk()
        ->assertJsonPath('data.trucks.0.plate', 'SUB-1');
    $this->postJson('/api/v1/logout')->assertNoContent();
    expect($owner->tokens()->exists())->toBeFalse();
});

describe('what the owner is due', function (): void {
    it('charges delivery fuel and standalone receipts only to the subcontracted owner', function (): void {
        $run = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2));
        $range = '?from='.$this->closed->start->toDateString().'&to='.$this->closed->end->toDateString();
        $before = $this->getJson('/api/v1/expenses/overview'.$range)->assertOk()->json('data.total_cents');
        ($this->fuelOnRun)($run, 200_000);
        ($this->fill)(100_000, $this->closed->start->copy()->addDays(4));
        $cutoff = ($this->cutoff)(($this->statement)(), $this->closed->start->toDateString());
        expect($cutoff['fuel_cents'])->toBe(300_000)->and($cutoff['net_cents'])->toBe(580_000);
        $this->getJson('/api/v1/expenses/overview'.$range)->assertOk()->assertJsonPath('data.total_cents', $before);
        $this->getJson('/api/v1/finance/expense-lines'.$range)->assertOk()->assertJsonPath('data.total_cents', $before);
        $this->getJson('/api/v1/finance/sales'.$range)->assertOk()->assertJsonPath('data.totals.expenses_cents', $before);
        $this->getJson('/api/v1/fuel'.$range)->assertOk()->assertJsonFragment(['fuel_billed_to_owner' => true]);
        $this->getJson('/api/v1/fuel/trips')->assertOk()->assertJsonFragment(['fuel_billed_to_owner' => true]);
    });

    it('owes the owner their share of the cutoff less fuel, allowances and maintenance', function (): void {
        $first = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2), driverAllowance: 100_000);
        ($this->haul)(500_000, $this->closed->start->copy()->addDays(5));
        ($this->fuelOnRun)($first, 200_000);
        ($this->fill)(100_000, $this->closed->start->copy()->addDays(4));
        ($this->service)(50_000, $this->closed->start->copy()->addDays(6));

        $body = ($this->payables)()->assertOk()->json('data');
        $owners = ($this->group)($body, 'truck_owners');

        expect($owners['count'])->toBe(1)
            ->and($owners['lines'][0]['name'])->toBe('Jun Abad')
            ->and($owners['lines'][0]['amount_cents'])->toBe(880_000 + 440_000 - 300_000 - 100_000 - 50_000)
            ->and($owners['lines'][0]['in_flight_cents'])->toBe(0)
            ->and($owners['lines'][0]['detail'])->toBe(
                "SUB-1 · {$this->closed->label()} · 2 runs ₱13,200.00 − fuel ₱3,000.00 − allowance ₱1,000.00 − maintenance ₱500.00",
            )
            ->and($owners['lines'][0]['settle_at'])->toBe('/payables/owners')
            ->and($owners['lines'][0]['trucker_id'])->toBe($this->owner->getKey())
            ->and($owners['lines'][0]['period_start'])->toBe($this->closed->start->toDateString())
            ->and($owners['lines'][0]['period_end'])->toBe($this->closed->end->toDateString())
            ->and($owners['lines'][0]['due_on'])->toBe($this->calendar->releaseFor($this->closed->end)->toDateString());

        expect(($this->group)($body, 'truckers')['count'])->toBe(0)
            ->and($body['total_cents'])->toBe(870_000);
    });

    it('follows the rule: income less allowance and fuel, less the 12% company share', function (): void {
        $run = ($this->haul)(500_000, $this->closed->start->copy()->addDays(2), driverAllowance: 100_000);
        ($this->fuelOnRun)($run, 100_000);

        $cutoff = ($this->cutoff)(($this->statement)(), $this->closed->start->toDateString());

        expect($cutoff['gross_cents'])->toBe(500_000)
            ->and($cutoff['commission_cents'])->toBe(60_000)
            ->and($cutoff['share_cents'])->toBe(440_000)
            ->and($cutoff['allowance_cents'])->toBe(100_000)
            ->and($cutoff['fuel_cents'])->toBe(100_000)
            ->and($cutoff['maintenance_cents'])->toBe(0)
            ->and($cutoff['costs_cents'])->toBe(200_000)
            ->and($cutoff['net_cents'])->toBe(240_000);

        expect(($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['lines'][0]['amount_cents'])
            ->toBe(240_000);
    });

    it('deducts only the company-paid entry when a trip also has owner-paid fuel', function (): void {
        $run = ($this->haul)(500_000, $this->closed->start->copy()->addDays(2));
        $log = DeliveryLog::where('trip_id', $run->id)->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/v1/delivery-logs/{$log->id}/fuel-entries", [
            'filled_on' => $this->closed->start->copy()->addDays(2)->toDateString(),
            'litres' => 25, 'amount_cents' => 150_000, 'paid_by_owner' => true,
        ])->assertCreated();
        $this->postJson("/api/v1/delivery-logs/{$log->id}/fuel-entries", [
            'filled_on' => $this->closed->start->copy()->addDays(2)->toDateString(),
            'litres' => 10, 'amount_cents' => 60_000, 'paid_by_owner' => false,
        ])->assertCreated();

        $statement = ($this->statement)();
        $cutoff = ($this->cutoff)($statement, $this->closed->start->toDateString());
        $data = app(OwnerBillingStatement::class)->data($statement['owners'][0], $cutoff);

        expect($cutoff['fuel_cents'])->toBe(60_000)
            ->and($cutoff['costs_cents'])->toBe(60_000)
            ->and($cutoff['net_cents'])->toBe(380_000)
            ->and($data['rows']->sole()['fuel_cents'])->toBe(60_000)
            ->and($data['rows']->sole()['fuel_paid_by_owner'])->toBeTrue();
        expect(view('pdf.owner-billing-statement', $data)->render())->toContain('Paid by owner');
    });

    it('bills standalone fills on days without trips, shows receipts and freezes settled fuel', function (): void {
        $day = $this->closed->start->copy()->addDay();
        ($this->fill)(125_000, $day);
        ($this->fill)(75_000, $this->closed->end);
        $receipt = 'OR-'.$day->format('md');
        $statement = ($this->statement)();
        $cutoff = ($this->cutoff)($statement, $this->closed->start->toDateString());
        $data = app(OwnerBillingStatement::class)->data($statement['owners'][0], $cutoff);

        expect($cutoff['runs_count'])->toBe(0)
            ->and($cutoff['net_cents'])->toBe(-200_000)
            ->and($data['fuelCharges']->pluck('on')->all())->toBe([$day->toDateString(), $this->closed->end->toDateString()])
            ->and($data['fuelCharges']->sum('cents'))->toBe(200_000)
            ->and(view('pdf.owner-billing-statement', $data)->render())->toContain('Daily fuel expenses', 'Receipt number', $receipt, '2,000.00');
        $lines = ($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['lines'];
        expect(collect($lines)->firstWhere('trucker_id', $this->owner->id)['period_start'])->toBe($cutoff['start']);
        ($this->settle)()->assertCreated()->assertJsonPath('data.amount_cents', -200_000);
        $fill = FuelRecord::where('vehicle_id', $this->truck->id)->where('receipt_no', $receipt)->sole();
        $this->deleteJson('/api/v1/fuel/'.$fill->id)->assertNoContent();
        $settled = ($this->cutoff)(($this->statement)(), $cutoff['start']);
        expect($settled['state'])->toBe('paid')
            ->and($settled['fuel_cents'])->toBe(200_000)
            ->and($settled['costs'][0]['receipt_no'])->toBe($receipt);
        ($this->settle)()->assertUnprocessable();
    });

    it('matches each expense receipt only once and keeps different same-day purchases', function (): void {
        $day = $this->closed->start->copy()->addDays(2);
        $run = ($this->haul)(500_000, $day);
        ($this->fill)(100_000, $day);
        $receipt = 'OR-'.$day->format('md');
        $path = '/api/v1/delivery-logs/'.$run->deliveryLog->id.'/fuel-entries';
        $payload = ['filled_on' => $day->toDateString(), 'litres' => 20, 'amount_cents' => 100_000, 'paid_by_owner' => false];
        foreach ([$receipt, 'OR-DIFFERENT'] as $number) {
            $this->postJson($path, [...$payload, 'receipt_no' => $number])->assertCreated();
        }
        $this->getJson($path)->assertOk()->assertJsonFragment(['receipt_no' => 'OR-DIFFERENT']);
        $start = $this->closed->start->toDateString();
        $cutoff = ($this->cutoff)(($this->statement)(), $start);
        expect($cutoff['fuel_cents'])->toBe(200_000)
            ->and(array_column($cutoff['costs'], 'receipt_no'))->toBe([$receipt, 'OR-DIFFERENT'])
            ->and($cutoff['net_cents'])->toBe(240_000);
        $ownerLine = collect(($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['lines'])
            ->firstWhere('trucker_id', $this->owner->id);
        expect($ownerLine['amount_cents'])->toBe(240_000)
            ->and($ownerLine['truck_breakdown'][0]['net_cents'])->toBe(240_000);
        $login = User::factory()->create(['role' => Role::Trucker]);
        $this->owner->update(['user_id' => $login->id]);
        $mobile = $this->actingAs($login)->getJson('/api/v1/owners/me/statement')->assertOk()->json('data.cutoffs');
        $charges = collect($mobile)->firstWhere('start', $start)['fuel_charges'];
        expect(array_column($charges, 'receipt_no'))->toBe([$receipt, 'OR-DIFFERENT'])
            ->and($charges[0])->not->toHaveKeys(['paid_with', 'detail']);
    });

    it('matches an older delivery entry without a receipt once per expense on the same day', function (): void {
        $day = $this->closed->start->copy()->addDay();
        $run = ($this->haul)(500_000, $day);
        ($this->fill)(100_000, $day);
        $path = '/api/v1/delivery-logs/'.$run->deliveryLog->id.'/fuel-entries';
        $payload = ['filled_on' => $day->toDateString(), 'litres' => 20, 'amount_cents' => 100_000, 'paid_by_owner' => false];
        $this->postJson($path, $payload)->assertCreated();
        $this->postJson($path, $payload)->assertCreated();
        $cutoff = ($this->cutoff)(($this->statement)(), $this->closed->start->toDateString());
        expect($cutoff['fuel_cents'])->toBe(200_000)
            ->and(collect($cutoff['costs'])->where('source', 'fill'))->toHaveCount(1)
            ->and(collect($cutoff['costs'])->where('source', 'run'))->toHaveCount(1);
    });

    it('flags possible duplicates across days and reconciles a confirmed receipt once', function (): void {
        $day = $this->closed->start->copy()->addDay();
        $run = ($this->haul)(500_000, $day);
        ($this->fill)(100_000, $day);
        $path = '/api/v1/delivery-logs/'.$run->deliveryLog->id.'/fuel-entries';
        $payload = ['filled_on' => $day->copy()->addDay()->toDateString(), 'litres' => 20, 'amount_cents' => 100_000, 'paid_by_owner' => false];
        $this->postJson($path, $payload)->assertCreated();
        $start = $this->closed->start->toDateString();
        $cutoff = ($this->cutoff)(($this->statement)(), $start);
        expect($cutoff['fuel_cents'])->toBe(200_000)
            ->and($cutoff['costs'][1]['detail'])->toContain('Check for a duplicate');
        $entry = $this->getJson($path)->assertOk()->json('data.0.id');
        $this->patchJson($path.'/'.$entry, [...$payload, 'receipt_no' => 'OR-'.$day->format('md')])->assertOk();
        $matched = ($this->cutoff)(($this->statement)(), $start);
        expect($matched['fuel_cents'])->toBe(100_000)->and($matched['costs'])->toHaveCount(1)
            ->and($matched['costs'][0]['trip_id'])->toBe($run->id);
    });

    it('keeps owner-paid receipts off the company sheet and out of deductions even when logged twice', function (): void {
        $day = $this->closed->start->copy()->addDay();
        $run = ($this->haul)(500_000, $day);
        $payload = ['vehicle_id' => $this->truck->id, 'litres' => 20, 'amount_cents' => 100_000, 'odometer_km' => 12345,
            'logged_at' => $day->copy()->setTime(9, 0)->toIso8601String(), 'status' => 'active', 'receipt_no' => 'OR-OWNER'];
        $id = $this->actingAs($this->admin)->postJson('/api/v1/fuel', [...$payload, 'paid_by_owner' => true])
            ->assertCreated()->assertJsonPath('data.paid_by_owner', true)->json('data.id');
        expect(FuelRecord::findOrFail($id)->isPosted())->toBeFalse();
        $path = '/api/v1/delivery-logs/'.$run->deliveryLog->id.'/fuel-entries';
        $this->postJson($path, ['filled_on' => $day->toDateString(), 'litres' => 20, 'amount_cents' => 100_000,
            'paid_by_owner' => false, 'receipt_no' => 'OR-OWNER'])->assertCreated();
        $this->postJson('/api/v1/fuel', [...$payload, 'receipt_no' => 'OR-2'])->assertCreated();
        $this->postJson($path, ['filled_on' => $day->toDateString(), 'litres' => null, 'amount_cents' => null,
            'paid_by_owner' => true, 'receipt_no' => 'OR-2'])->assertCreated();
        $start = $this->closed->start->toDateString();
        expect(($this->cutoff)(($this->statement)(), $start)['fuel_cents'])->toBe(0);
        $this->patchJson('/api/v1/fuel/'.$id, ['paid_by_owner' => false])->assertOk();
        expect(($this->cutoff)(($this->statement)(), $start)['fuel_cents'])->toBe(100_000);
        $this->patchJson('/api/v1/fuel/'.$id, ['paid_by_owner' => true])->assertOk();
        expect(($this->cutoff)(($this->statement)(), $start)['fuel_cents'])->toBe(0);
    });

    it('uses the fill date across cutoffs and excludes owner-paid, pending and cancelled purchases', function (): void {
        $day = $this->previous->end;
        $run = ($this->haul)(500_000, $this->closed->start->copy()->addDay());
        $path = '/api/v1/delivery-logs/'.$run->deliveryLog->id.'/fuel-entries';
        $payload = ['filled_on' => $day->toDateString(), 'litres' => 20, 'amount_cents' => 100_000];
        $this->actingAs($this->admin)->postJson($path, [...$payload, 'paid_by_owner' => true])->assertCreated();
        $this->postJson($path, [...$payload, 'paid_by_owner' => false])->assertCreated();
        foreach (['active', 'pending', 'cancelled'] as $status) {
            FuelRecord::create(['vehicle_id' => $this->truck->id, 'amount_cents' => 50_000, 'litres' => 10, 'odometer_km' => 12345,
                'receipt_no' => 'OR-'.$status, 'logged_at' => $day->copy()->setTime(9, 0), 'status' => $status]);
        }
        $report = ($this->statement)();
        $previous = ($this->cutoff)($report, $this->previous->start->toDateString());
        expect($previous['fuel_cents'])->toBe(150_000)
            ->and(collect($previous['costs'])->pluck('receipt_no'))->toContain('OR-active')
            ->and(($this->cutoff)($report, $this->closed->start->toDateString())['fuel_cents'])->toBe(0);
    });

    it('charges the net owner payout to the selected balance only once', function (): void {
        ($this->haul)(500_000, $this->closed->start->copy()->addDays(2));
        $payout = ($this->settle)(['funding_source' => 'checking'])->assertCreated()->json('data.id');
        $data = app(RentalSettlementPdf::class)->data($payout);
        expect(view('pdf.rental-settlement', $data)->render())->toContain('Pending clearance', 'PHP 4,400.00', 'Owner share');
        $this->get("/api/v1/finance/payables/settlements/{$payout}/documents.pdf")->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        ($this->settle)(['funding_source' => 'savings'])->assertUnprocessable();

        $this->assertDatabaseHas('company_cash_flow_movements', [
            'company_id' => $this->company->id, 'kind' => 'owner_payout', 'reference' => $payout, 'budget_subcategory' => 'Operational',
            'checking_balance_cents' => -440_000, 'savings_balance_cents' => 0, 'cash_on_hand_cents' => 0,
        ]);
    });

    it('keeps one line per cutoff', function (): void {
        ($this->haul)(1_000_000, $this->previous->start->copy()->addDays(3));
        ($this->haul)(500_000, $this->closed->start->copy()->addDays(3));

        $lines = collect(($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['lines']);

        expect($lines)->toHaveCount(2)
            ->and($lines->pluck('period_start')->all())->toBe([
                $this->previous->start->toDateString(),
                $this->closed->start->toDateString(),
            ])
            ->and($lines->pluck('amount_cents')->all())->toBe([880_000, 440_000]);
    });

    it('settles only the selected subcontractor cutoff across adjacent billing days', function (): void {
        ($this->haul)(1_000_000, $this->previous->end->copy());
        ($this->haul)(500_000, $this->closed->start->copy());

        $url = '/api/v1/finance/payables/trucks?basis=owner&date=';
        ($this->settle)(['cleared' => true])->assertCreated();

        $this->getJson($url.$this->closed->start->toDateString())->assertOk()
            ->assertJsonPath('data.owner_payments.0.id', $this->owner->id)
            ->assertJsonPath('data.owner_payments.0.state', 'paid')
            ->assertJsonPath('data.owner_payments.0.settlement.amount_cents', 440_000)
            ->assertJsonPath('data.total_cents', 0);

        $this->getJson($url.$this->previous->end->toDateString())->assertOk()
            ->assertJsonPath('data.owner_payments.0.id', $this->owner->id)
            ->assertJsonPath('data.owner_payments.0.state', 'unpaid')
            ->assertJsonPath('data.owner_payments.0.settlement', null)
            ->assertJsonPath('data.trucks.0.owner_cents', 880_000)
            ->assertJsonPath('data.total_cents', 880_000);
    });

    it('splits an unpaid owner cutoff by truck without duplicating the settlement', function (): void {
        $another = Vehicle::create([
            'plate' => 'SUB-2', 'model' => 'Hino', 'registration_no' => 'R22',
            'capacity_kg' => 15_000, 'status' => StatusValue::Available->value,
            'arrangement' => VehicleArrangement::SubContracted->value,
            'share_bp' => 1200, 'owner_trucker_id' => $this->owner->getKey(),
        ]);
        $day = $this->closed->start->copy()->addDays(2);
        ($this->haul)(1_000_000, $day);
        $run = ($this->haul)(100_000, $day, $another);
        ($this->fuelOnRun)($run, 100_000);
        ($this->haul)(500_000, $this->previous->start->copy()->addDays(2));

        $url = '/api/v1/finance/payables/trucks?basis=owner&date='.$day->toDateString();
        $this->actingAs($this->admin)->getJson($url)->assertOk()
            ->assertJsonPath('data.start', $this->closed->start->toDateString())
            ->assertJsonPath('data.end', $this->closed->end->toDateString())
            ->assertJsonPath('data.trucks.0.plate', 'SUB-1')
            ->assertJsonPath('data.trucks.0.owner_cents', 880_000)
            ->assertJsonPath('data.trucks.1.plate', 'SUB-2')
            ->assertJsonPath('data.trucks.1.owner_cents', -12_000)
            ->assertJsonPath('data.total_cents', 868_000);
        ($this->settle)(['cleared' => true])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.total_cents', 0);
    });

    it('edits only the subcontracted truck rate and freezes earned shares on previously posted trips', function (): void {
        $this->owner->update(['business_name' => 'Abad Hauling', 'phone' => '09171234567']);
        $day = $this->closed->start->copy()->addDays(2);
        $original = ($this->haul)(1_000_005, $day);
        $rates = '/api/v1/finance/payables/subcontractor-rates';
        $url = "{$rates}/{$this->truck->id}";
        $this->actingAs($this->admin)->getJson($rates)->assertOk()
            ->assertJsonPath('data.0.plate', $this->truck->plate)
            ->assertJsonPath('data.0.owner_id', $this->owner->id)
            ->assertJsonPath('data.0.owner_business_name', 'Abad Hauling')
            ->assertJsonPath('data.0.owner_phone', '09171234567')
            ->assertJsonPath('data.0.share_bp', 1200);
        expect(($this->statement)()['owners'][0]['phone'])->toBe('09171234567');

        $accountant = User::factory()->create(['role' => 'accountant']);
        $this->actingAs($accountant)->getJson($rates)->assertOk();
        $this->patchJson($url, ['share_bp' => 1875])->assertForbidden();

        $this->actingAs($this->admin)->patchJson($url, ['share_bp' => 5001])->assertJsonValidationErrors('share_bp');
        $this->patchJson($url, ['share_bp' => 1875])->assertOk()
            ->assertJsonPath('data.share_bp', 1875)
            ->assertJsonPath('data.owner_id', $this->owner->id);
        $changed = ($this->haul)(1_000_000, $day->copy()->addDay());
        $this->patchJson($url, ['share_bp' => 0])->assertOk()->assertJsonPath('data.share_bp', 0);
        $zero = ($this->haul)(1_000_000, $day->copy()->addDays(2));

        expect($original->refresh()->commission_bp)->toBe(1200)
            ->and($original->commission_cents)->toBe(120_001)
            ->and($changed->commission_bp)->toBe(1875)
            ->and($zero->commission_bp)->toBe(0)
            ->and($this->truck->refresh()->owner_trucker_id)->toBe($this->owner->id);
        $this->getJson('/api/v1/finance/payables/trucks?basis=owner&date='.$day->toDateString())->assertOk()
            ->assertJsonPath('data.trucks.0.owner_cents', 880_004 + 812_500 + 1_000_000);
    });

    it('does not ask for the cutoff still running', function (): void {
        ($this->haul)(1_000_000, now());

        $body = ($this->payables)()->assertOk()->json('data');

        expect(($this->group)($body, 'truck_owners')['count'])->toBe(0)
            ->and($body['total_cents'])->toBe(0);

        $open = ($this->cutoff)(($this->statement)(), $this->closed->end->copy()->addDay()->toDateString());

        expect($open['state'])->toBe('open')
            ->and($open['share_cents'])->toBe(880_000);
    });

    it('shows the costs swallowing the share rather than hiding the cutoff', function (): void {
        $run = ($this->haul)(200_000, $this->closed->start->copy()->addDays(2));
        ($this->fuelOnRun)($run, 300_000);

        $line = ($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['lines'][0];

        expect($line['amount_cents'])->toBe(0)
            ->and($line['detail'])->toContain('costs exceed the share by ₱1,240.00');
    });

    it('treats a rented share truck the same way', function (): void {
        $landlord = Trucker::factory()->approved()->create(['name' => 'Delfin Uy', 'licence_no' => null]);

        $rented = Vehicle::create([
            'plate' => 'TEN-1', 'model' => 'Hino', 'registration_no' => 'R1',
            'capacity_kg' => 15_000, 'status' => StatusValue::Available->value,
            'arrangement' => VehicleArrangement::RentedShare->value,
            'wheels' => 10, 'share_bp' => 1500, 'owner_trucker_id' => $landlord->getKey(),
        ]);

        $run = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2), $rented, helperAllowance: 50_000);
        ($this->fuelOnRun)($run, 100_000);

        $body = ($this->payables)()->assertOk()->json('data');
        $line = ($this->group)($body, 'truck_owners')['lines'][0];

        expect(($this->group)($body, 'truck_owners')['count'])->toBe(1)
            ->and($line['name'])->toBe('Delfin Uy')
            ->and($line['amount_cents'])->toBe(850_000 - 100_000 - 50_000)
            ->and($line['detail'])->toBe("TEN-1 · {$this->closed->label()} · 1 run ₱8,500.00 − fuel ₱1,000.00 − allowance ₱500.00")
            ->and(($this->group)($body, 'rented_trucks')['count'])->toBe(0)
            ->and($body['total_cents'])->toBe(700_000);
    });
});

it('queues one statement for the owner on the billing date', function (): void {
    Queue::fake([SendOwnerDocument::class]);
    Mail::fake();
    config(['mail.default' => 'smtp']);

    $this->owner->update(['billing_email' => 'billing@example.com', 'billing_cc_email' => 'accounting@example.com']);
    ($this->haul)(100_000, Carbon::parse('2026-10-25'));
    ($this->haul)(500_000, Carbon::parse('2026-10-26'));
    ($this->haul)(600_000, Carbon::parse('2026-10-31'));

    $this->travelTo(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    $this->artisan('cargo:owner-billing-emails')->assertSuccessful();
    Queue::assertNotPushed(SendOwnerDocument::class);

    $this->travelTo(Carbon::parse('2026-11-30 10:00:00', 'Asia/Manila'));
    $this->artisan('cargo:owner-billing-emails')->assertSuccessful();
    $this->artisan('cargo:owner-billing-emails')->assertSuccessful();
    Queue::assertPushed(SendOwnerDocument::class, 1);
    app()->call([Queue::pushed(SendOwnerDocument::class)->sole(), 'handle']);

    Mail::assertSent(OwnerDocument::class, fn (OwnerDocument $mail): bool => $mail->hasTo('billing@example.com')
        && $mail->hasCc('accounting@example.com')
        && $mail->hasSubject('Statement of Account | Oct 26, 2026 to Nov 5, 2026')
        && $mail->attachments()[0]->as === 'statement-of-account-jun-abad-2026-10-26-to-2026-11-05.pdf'
        && str_contains($mail->render(), '2 trips and a net amount of PHP 9,680.00'));
});

it('bills owner cutoffs 25 days later and downloads a statement with the posted wages', function (): void {
    $zone = PricingZone::create(['name' => 'Local', 'code' => 'LOCAL', 'min_km' => 0, 'max_km' => 25, 'status' => 'active']);
    ($this->haul)(100_000, Carbon::parse('2026-10-25'))->update([
        'trip_type' => 'stock_transfer', 'pricing_zone_id' => $zone->id,
    ]);
    $haul = ($this->haul)(3_001_800, Carbon::parse('2026-10-26'), driverAllowance: 50_000);
    $helpers = collect(['Alex Reyes', 'Jamie Cruz'])->map(fn (string $name): Driver => Driver::create(['name' => $name, 'role' => 'helper']));
    $haul->setHelpers($helpers->pluck('id')->all());
    $this->actingAs($this->admin)->patchJson("/api/v1/trips/{$haul->id}", [
        'driver_salary_cents' => 200_000, 'helper_salary_cents' => 420_000, 'trip_type' => 'special',
    ])->assertOk();
    ($this->fuelOnRun)($haul, 50_000);

    $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
    $query = 'from=2026-10-25&to=2026-11-25&trucker='.$this->owner->id;
    $owner = $this->getJson("/api/v1/finance/payables/owners?{$query}")->assertOk()->json('data.owners.0');
    $periods = collect($owner['cutoffs'])->keyBy('start');
    $cutoff = $periods['2026-10-26'];

    expect($periods['2026-10-16']['end'])->toBe('2026-10-25')
        ->and($periods['2026-10-16']['gross_cents'])->toBe(100_000)
        ->and($cutoff['end'])->toBe('2026-11-05')
        ->and($cutoff['due_on'])->toBe('2026-11-30')
        ->and($periods['2026-11-06']['due_on'])->toBe('2026-12-10')
        ->and($periods['2026-11-16']['due_on'])->toBe('2026-12-20')
        ->and($cutoff['wages_cents'])->toBe(620_000)
        ->and($cutoff['net_cents'])->toBe(1_921_584);

    $this->getJson('/api/v1/finance/payables/trucks?basis=owner')->assertOk()
        ->assertJsonPath('data.start', '2026-10-26')
        ->assertJsonPath('data.end', '2026-11-05')
        ->assertJsonPath('data.billing_on', '2026-11-30')
        ->assertJsonPath('data.trucks.0.owner_cents', 1_921_584);

    $data = app(OwnerBillingStatement::class)->data($owner, $cutoff);
    expect($data['rows']->sole()['driver_salary_cents'])->toBe(200_000)
        ->and($data['rows']->sole()['helper_salary_cents'])->toBe(420_000)
        ->and($data['rows']->sole()['total_wages_cents'])->toBe(620_000)
        ->and($data['rows']->sole()['helpers'])->toBe(['Alex Reyes', 'Jamie Cruz'])
        ->and($data['rows']->sole()['run_net_cents'])->toBe($cutoff['net_cents']);
    expect(view('pdf.owner-billing-statement', $data)->render())
        ->toContain('Statement of Account', 'BUKIDNON', 'Special trip', 'Helper 1', 'Helper 2', 'Admin fee (%)', '>12%</span>', 'Net amount');
    $stockTransfer = app(OwnerBillingStatement::class)->data($owner, $periods['2026-10-16']);
    expect($stockTransfer['rows']->sole()['zone'])->toBeNull();
    expect(view('pdf.owner-billing-statement', $stockTransfer)->render())
        ->toContain('Stock transfer');

    $expenses = collect($this->getJson('/api/v1/finance/expense-lines?from=2026-10-26&to=2026-11-05')
        ->assertOk()->json('data.lines'));
    $tripCosts = $expenses->where('source', 'trip')->where('record_id', $haul->id);
    $truckReport = $this->getJson('/api/v1/finance/truck-report?period=day&date=2026-10-26')
        ->assertOk()->json('data');
    $unit = collect($truckReport['trucks'])->firstWhere('truck.plate', 'SUB-1');

    $companyCosts = $cutoff['costs_cents'] - $cutoff['fuel_cents'];
    expect($cutoff['fuel_cents'])->toBe(50_000)
        ->and($tripCosts->where('kind', 'Fuel'))->toBeEmpty()
        ->and($tripCosts->sum('amount_cents'))->toBe($companyCosts)
        ->and($tripCosts->whereIn('kind', ['Driver salary', 'Helper salary'])->sum('amount_cents'))->toBe($cutoff['wages_cents'])
        ->and(collect($unit['lines'])->where('source', 'trip')->sum('amount_cents'))->toBe($companyCosts);

    $response = $this->get("/api/v1/finance/payables/owners/{$this->owner->id}/statement.pdf?from=2026-10-26&to=2026-11-05")
        ->assertOk()->assertDownload('statement-of-account-jun-abad-2026-10-26-to-2026-11-05.pdf');
    expect($response->getContent())->toStartWith('%PDF-');
});

it('retains legacy settlements and keeps their trips and costs out of overlapping owner bills', function (): void {
    $old = ($this->haul)(500_000, Carbon::parse('2026-10-27'), driverAllowance: 100_000);
    $earning = WalletEntry::where('trip_id', $old->id)->where('kind', WalletEntryKind::Earning->value)->firstOrFail();
    app(WalletService::class)->payOutCutoff(
        $this->owner, [$earning->id], 100_000, 'Legacy allowance',
        Carbon::parse('2026-10-16'), Carbon::parse('2026-10-31'), '16–31 Oct 2026', cleared: true, fundingSource: 'checking', subcategory: 'Operational',
    );

    ($this->haul)(100_000, Carbon::parse('2026-11-03'), driverAllowance: 25_000);
    $this->travelTo(Carbon::parse('2026-11-30'));
    $url = '/api/v1/finance/payables/owners?from=2026-10-26&to=2026-11-05&trucker='.$this->owner->id;
    $periods = collect($this->getJson($url)->assertOk()->json('data.owners.0.cutoffs'))->keyBy('end');

    expect($periods['2026-10-31']['state'])->toBe('paid')
        ->and($periods['2026-10-31']['net_cents'])->toBe(340_000)
        ->and($periods['2026-11-05']['runs_count'])->toBe(1)
        ->and($periods['2026-11-05']['costs_cents'])->toBe(25_000)
        ->and($periods['2026-11-05']['net_cents'])->toBe(63_000);

    ($this->settle)(['start' => '2026-10-26', 'end' => '2026-11-05', 'cleared' => true])->assertCreated();
    $settled = collect($this->getJson($url)->assertOk()->json('data.owners.0.cutoffs'))->firstWhere('end', '2026-11-05');
    expect($settled['state'])->toBe('paid')->and($settled['allowance_cents'])->toBe(25_000);
});

describe('the statement', function (): void {
    it('prints the customer rate band when a trip has no direct pricing zone', function (): void {
        $day = $this->closed->start->copy()->addDay();
        $rate = $this->customer->rates()->create(['label' => 'Customer band', 'amount_cents' => 500_000]);
        $rate->forceFill(['zone_rate' => ['band' => ['code' => 'D']]])->save();
        $zone = PricingZone::create(['name' => 'Local', 'code' => 'A1', 'min_km' => 0, 'max_km' => 25, 'status' => 'active']);
        ($this->haul)(500_000, $day)->forceFill(['pricing_zone_id' => $zone->id, 'customer_rate_id' => $rate->id])->save();
        ($this->haul)(500_000, $day->copy()->addDay())->forceFill(['pricing_zone_id' => null, 'customer_rate_id' => $rate->id])->save();

        $report = ($this->statement)();
        $cutoff = ($this->cutoff)($report, $this->closed->start->toDateString());
        $data = app(OwnerBillingStatement::class)->data($report['owners'][0], $cutoff);
        expect($data['rows']->pluck('zone')->all())->toBe(['A1', 'D'])
            ->and(view('pdf.owner-billing-statement', $data)->render())->toContain('<td>A1</td>', '<td>D</td>')
            ->and($cutoff['net_cents'])->toBe(880_000);
    });

    it('lists every run and every cost behind the figure', function (): void {
        $first = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2));
        ($this->haul)(500_000, $this->closed->start->copy()->addDays(5));
        ($this->fuelOnRun)($first, 200_000);
        ($this->fill)(100_000, $this->closed->start->copy()->addDays(4));

        $statement = ($this->statement)();
        $owner = $statement['owners'][0];
        $cutoff = ($this->cutoff)($statement, $this->closed->start->toDateString());

        expect($owner['name'])->toBe('Jun Abad')
            ->and($owner['plates'])->toBe(['SUB-1'])
            ->and($owner['trucks'][0]['owner_keeps_bp'])->toBe(8800)
            ->and($owner['trucks'][0]['arrangement'])->toBe('subcontracted')
            ->and($cutoff['state'])->toBe('unpaid')
            ->and($cutoff['runs'])->toHaveCount(2)
            ->and($cutoff['runs'][0]['reference'])->toBe($first->reference)
            ->and($cutoff['runs'][0]['gross_cents'])->toBe(1_000_000)
            ->and($cutoff['runs'][0]['share_cents'])->toBe(880_000)
            ->and($cutoff['runs'][0]['fleet_keeps_bp'])->toBe(1200)
            ->and($cutoff['runs'][0]['plate'])->toBe('SUB-1')
            ->and(collect($cutoff['costs'])->pluck('cents')->all())->toBe([200_000, 100_000])
            ->and($cutoff['gross_cents'])->toBe(1_500_000)
            ->and($cutoff['commission_cents'])->toBe(180_000)
            ->and($cutoff['share_cents'])->toBe(1_320_000)
            ->and($cutoff['fuel_cents'])->toBe(300_000)
            ->and($cutoff['costs_cents'])->toBe(300_000)
            ->and($cutoff['net_cents'])->toBe(1_020_000)
            ->and($owner['totals']['unpaid_cents'])->toBe(1_020_000)
            ->and($owner['totals']['costs_cents'])->toBe(300_000);

        expect(($this->cutoff)($statement, $this->previous->start->toDateString())['state'])->toBe('nothing');
    });

    it('shows how each run\'s share and each peso of cost came about', function (): void {
        $run = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2), driverAllowance: 100_000, helperAllowance: 40_000);
        ($this->fuelOnRun)($run, 200_000);
        ($this->fill)(100_000, $this->closed->start->copy()->addDays(4));
        ($this->service)(50_000, $this->closed->start->copy()->addDays(6));

        $cutoff = ($this->cutoff)(($this->statement)(), $this->closed->start->toDateString());
        $line = $cutoff['runs'][0];

        expect($line['customer'])->toBe($this->customer->name)
            ->and($line['price_cents'])->toBe(1_000_000)
            ->and($line['vat_in_price_cents'])->toBe(1_000_000 - $line['gross_cents'])
            ->and($line['vat_treatment_label'])->toBe($this->customer->vatTreatment()->label())
            ->and($line['commission_cents'])->toBe($line['gross_cents'] - $line['share_cents'])
            ->and($line['fleet_keeps_bp'])->toBe(1200);

        $costs = collect($cutoff['costs']);

        expect($costs->pluck('kind')->all())->toBe(['fuel', 'allowance', 'allowance', 'fuel', 'maintenance'])
            ->and($costs->pluck('source')->all())->toBe(['run', 'run', 'run', 'fill', 'job'])
            ->and($costs->pluck('cents')->all())->toBe([200_000, 100_000, 40_000, 100_000, 50_000])
            ->and($costs[0]['label'])->toBe("Run {$run->reference}")
            ->and($costs[0]['litres'])->toEqual(40)
            ->and($costs[1]['label'])->toBe("Driver allowance · run {$run->reference}")
            ->and($costs[2]['label'])->toBe("Helper allowance · run {$run->reference}")
            ->and($costs[3]['label'])->toBe('Fill · OR-'.$this->closed->start->copy()->addDays(4)->format('md'))
            ->and($costs[3]['plate'])->toBe('SUB-1')
            ->and($costs[4]['label'])->toBe('Brake pads')
            ->and($costs[4]['detail'])->toBe('JO-'.$this->closed->start->copy()->addDays(6)->format('md'))
            ->and($costs->sum('cents'))->toBe($cutoff['costs_cents'])
            ->and($cutoff['allowance_cents'])->toBe(140_000)
            ->and($cutoff['maintenance_cents'])->toBe(50_000);
    });
});

describe('settling a cutoff', function (): void {
    beforeEach(function (): void {
        $this->run = ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2), driverAllowance: 100_000);
        ($this->haul)(500_000, $this->closed->start->copy()->addDays(5));
        ($this->fuelOnRun)($this->run, 200_000);
        ($this->fill)(100_000, $this->closed->start->copy()->addDays(4));
    });

    it('pays the share less costs and takes the costs off the wallet', function (): void {
        $date = $this->closed->end->copy()->addDay()->toDateString();
        $reportUrl = '/api/v1/finance/payables/trucks?basis=owner&date='.$this->closed->end->toDateString();
        $this->actingAs($this->admin)->getJson($reportUrl)->assertOk()
            ->assertJsonPath('data.owner_payments.0.id', $this->owner->id)
            ->assertJsonPath('data.owner_payments.0.state', 'unpaid')
            ->assertJsonPath('data.owner_payments.0.settlement', null);

        $payout = ($this->settle)(['method' => 'cash', 'cleared' => true, 'reference' => 'CV-1001', 'occurred_on' => $date])
            ->assertCreated()
            ->json('data');

        expect($payout['kind'])->toBe('payout')
            ->and($payout['amount_cents'])->toBe(-920_000)
            ->and($payout['status'])->toBe('paid')
            ->and($payout['reference'])->toBe('CV-1001')
            ->and($payout['period_start'])->toBe($this->closed->start->toDateString())
            ->and($payout['period_end'])->toBe($this->closed->end->toDateString());

        $costs = WalletEntry::query()
            ->where('trucker_id', $this->owner->getKey())
            ->where('kind', WalletEntryKind::Adjustment->value)
            ->firstOrFail();

        expect($costs->amount_cents)->toBe(-400_000)
            ->and($costs->note)->toBe("Fuel ₱3,000.00, allowances ₱1,000.00 on {$this->closed->label()}")
            ->and($costs->settled_by)->toBe($payout['id'])
            ->and(WalletEntry::balanceFor($this->owner->getKey()))->toBe(0);

        expect(WalletEntry::query()
            ->where('trucker_id', $this->owner->getKey())
            ->where('kind', WalletEntryKind::Earning->value)
            ->whereNull('settled_by')
            ->count())->toBe(0);

        $body = ($this->payables)()->assertOk()->json('data');

        expect(($this->group)($body, 'truck_owners')['count'])->toBe(0)
            ->and($body['total_cents'])->toBe(0);

        $cutoff = ($this->cutoff)(($this->statement)(), $this->closed->start->toDateString());

        expect($cutoff['state'])->toBe('paid')
            ->and($cutoff['settlement']['kind'])->toBe('payout')
            ->and($cutoff['settlement']['amount_cents'])->toBe(920_000)
            ->and($cutoff['runs'][0]['state'])->toBe('paid');
        $this->getJson($reportUrl)->assertOk()
            ->assertJsonPath('data.owner_payments.0.state', 'paid')
            ->assertJsonPath('data.owner_payments.0.due_on', $cutoff['due_on'])
            ->assertJsonPath('data.owner_payments.0.settlement.occurred_on', $date)
            ->assertJsonPath('data.owner_payments.0.settlement.reference', 'CV-1001')
            ->assertJsonPath('data.owner_payments.0.net_cents', 920_000);
    });

    it('keeps the cutoff on the list while the transfer is on its way', function (): void {
        $payout = ($this->settle)()->assertCreated()->json('data');

        $body = ($this->payables)()->assertOk()->json('data');
        $line = ($this->group)($body, 'truck_owners')['lines'][0];

        expect($line['amount_cents'])->toBe(920_000)
            ->and($line['in_flight_cents'])->toBe(920_000)
            ->and($body['in_flight_cents'])->toBe(920_000);

        expect(($this->cutoff)(($this->statement)(), $this->closed->start->toDateString())['state'])->toBe('processing');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/truckers/{$this->owner->id}/wallet/{$payout['id']}/confirm")
            ->assertOk();

        expect(($this->group)(($this->payables)()->assertOk()->json('data'), 'truck_owners')['count'])->toBe(0);
    });

    it('will not settle the same cutoff twice', function (): void {
        ($this->settle)()->assertCreated();

        ($this->settle)()
            ->assertStatus(422)
            ->assertJsonPath('message', "The {$this->closed->label()} cutoff has already been settled for Jun Abad.");
    });

    it('only settles a real cutoff, and only once it has closed', function (): void {
        ($this->settle)([
            'start' => $this->closed->start->copy()->addDay()->toDateString(),
            'end' => $this->closed->end->toDateString(),
        ])->assertStatus(422);

        $open = $this->calendar->between(now(), now())[0];

        ($this->settle)([
            'start' => $open->start->toDateString(),
            'end' => $open->end->toDateString(),
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', "The {$open->label()} cutoff has not closed yet.");
    });
});

describe('the transaction history', function (): void {
    it('lists each settlement with the cutoff it covers and how many runs it paid', function (): void {
        ($this->haul)(1_000_000, $this->previous->start->copy()->addDays(3));
        $run = ($this->haul)(500_000, $this->closed->start->copy()->addDays(2));
        ($this->haul)(400_000, $this->closed->start->copy()->addDays(5));
        ($this->fuelOnRun)($run, 100_000);

        expect(($this->history)())->toBe([]);

        ($this->settle)([
            'start' => $this->previous->start->toDateString(),
            'end' => $this->previous->end->toDateString(),
            'method' => 'cash',
            'cleared' => true,
            'reference' => 'CV-1',
        ])->assertCreated();

        ($this->settle)(['reference' => 'CV-2'])->assertCreated();

        $history = collect(($this->history)());

        expect($history)->toHaveCount(3)
            ->and($history->pluck('kind')->all())->toBe(['payout', 'adjustment', 'payout'])
            ->and($history[0]['amount_cents'])->toBe(-(440_000 + 352_000 - 100_000))
            ->and($history[0]['state'])->toBe('processing')
            ->and($history[0]['reference'])->toBe('CV-2')
            ->and($history[0]['period_label'])->toBe($this->closed->label())
            ->and($history[0]['runs_count'])->toBe(2)
            ->and($history[1]['amount_cents'])->toBe(-100_000)
            ->and($history[1]['state'])->toBe('charged')
            ->and($history[1]['description'])->toBe("Fuel ₱1,000.00 on {$this->closed->label()}")
            ->and($history[2]['amount_cents'])->toBe(-880_000)
            ->and($history[2]['state'])->toBe('paid')
            ->and($history[2]['method'])->toBe('cash')
            ->and($history[2]['period_label'])->toBe($this->previous->label())
            ->and($history[2]['runs_count'])->toBe(1);
    });
});

describe('when the costs swallow the share', function (): void {
    it('still charges the costs and leaves the owner owing the difference', function (): void {
        $run = ($this->haul)(200_000, $this->closed->start->copy()->addDays(2));
        ($this->fuelOnRun)($run, 300_000);

        $entry = ($this->settle)()->assertCreated()->json('data');

        expect($entry['kind'])->toBe('adjustment')
            ->and($entry['amount_cents'])->toBe(-300_000)
            ->and(WalletEntry::balanceFor($this->owner->getKey()))->toBe(-124_000);

        $body = ($this->payables)()->assertOk()->json('data');

        expect(($this->group)($body, 'truck_owners')['count'])->toBe(0)
            ->and($body['total_cents'])->toBe(0);

        expect(($this->cutoff)(($this->statement)(), $this->closed->start->toDateString())['state'])->toBe('paid');
    });
});

describe('who may do what', function (): void {
    it('lets the accountant read the statement and history but not pay', function (): void {
        $accountant = User::factory()->create(['role' => 'accountant']);

        ($this->haul)(1_000_000, $this->closed->start->copy()->addDays(2));

        $this->actingAs($accountant)->getJson('/api/v1/finance/payables/owners')->assertOk();
        $this->actingAs($accountant)->getJson("/api/v1/finance/payables/owners/{$this->owner->id}/history")->assertOk();

        $this->actingAs($accountant)
            ->postJson("/api/v1/finance/payables/owners/{$this->owner->id}/settle", [
                'start' => $this->closed->start->toDateString(),
                'end' => $this->closed->end->toDateString(),
            ])
            ->assertForbidden();
    });

    it('is closed to a dispatcher', function (): void {
        $dispatcher = User::factory()->create(['role' => 'dispatcher']);

        $this->actingAs($dispatcher)->getJson('/api/v1/finance/payables/owners')->assertForbidden();
        $this->actingAs($dispatcher)->getJson("/api/v1/finance/payables/owners/{$this->owner->id}/history")->assertForbidden();
    });
});
