<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;

beforeEach(function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
});

it('requires a contract rate for a new trip once the selected customer has rates', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $customer = Customer::create(['name' => 'North Retail', 'contact' => 'North dispatch']);
    $second = Customer::create(['name' => 'South Retail', 'contact' => 'South dispatch']);
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $quote = fn () => $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, 'weight_kg' => 500]);
    $defaultCents = $quote()->assertOk()->json('data.cents');
    expect($defaultCents)->toBeGreaterThan(0);

    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates')
        ->assertJsonPath('data.uses_eisenlink_default', false)->assertJsonPath('data.uses_company_zones', false);
    $this->postJson($path, ['label' => 'CDO to Butuan', 'amount_cents' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $rate = $this->postJson($path, ['label' => 'CDO to Butuan · 28 CBM', 'amount_cents' => 480_125, 'notes' => 'Per trip'])
        ->assertCreated()->assertJsonPath('data.amount_cents', 480_125)->json('data.id');
    $this->getJson($path)->assertOk()->assertJsonPath('data.rates.0.id', $rate)->assertJsonPath('data.rates.0.notes', 'Per trip');
    $this->getJson("/api/v1/pricing/customers/{$second->id}/rates")->assertOk()->assertJsonCount(0, 'data.rates');
    $this->putJson("/api/v1/pricing/customers/{$second->id}/rates/{$rate}", ['label' => 'Wrong customer', 'amount_cents' => 100])
        ->assertNotFound();
    $this->putJson("{$path}/{$rate}", ['label' => 'CDO to Butuan', 'amount_cents' => 495_000])
        ->assertOk()->assertJsonPath('data.amount_cents', 495_000)->assertJsonPath('data.notes', null);

    $autoQuote = fn (Customer $account) => $this->postJson('/api/v1/pricing/quote', [
        'customer_id' => $account->id, 'distance_km' => 34, 'weight_kg' => 500,
    ]);
    $autoQuote($customer)->assertOk()->assertJsonPath('data.customer_rate_id', $rate)->assertJsonPath('data.cents', 495_000);
    $autoQuote($second)->assertOk()->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.cents', $defaultCents);
    $secondRate = $customer->rates()->create(['label' => 'Another flat rate', 'amount_cents' => 500_000]);
    $autoQuote($customer)->assertOk()->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.cents', null)
        ->assertJsonPath('data.reason', 'This card has multiple fixed rates. Choose a rate for this trip.');
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'customer_rate_id' => $secondRate->id])
        ->assertOk()->assertJsonPath('data.customer_rate_id', $secondRate->id)->assertJsonPath('data.cents', 500_000);
    $secondRate->delete();

    $quote()->assertOk()->assertJsonPath('data.cents', $defaultCents);
    $booking = [
        'customer_id' => $customer->id,
        'origin' => 'Warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods', 'distance_total_m' => 34_000,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $this->postJson('/api/v1/trips', $booking)->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'price_cents' => 485_000])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $second->id])
        ->assertCreated()->assertJsonPath('data.price_cents', $defaultCents)->json('data.id');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $customer->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $customer->id, 'customer_rate_id' => $rate])
        ->assertOk()->assertJsonPath('data.price_cents', 495_000);

    $this->deleteJson("{$path}/{$rate}")->assertNoContent();
    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates');

    $eisenlink = Customer::create(['name' => 'Eisenlink', 'contact' => 'Dispatch']);
    $this->getJson("/api/v1/pricing/customers/{$eisenlink->id}/rates")->assertOk()
        ->assertJsonPath('data.uses_eisenlink_default', true);
    $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $eisenlink->id])
        ->assertCreated()->assertJsonPath('data.price_cents', $defaultCents);
});

it('uses company zones for CDI CDO until a customer rate is active', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $zone = zoneCard();
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $path = "/api/v1/pricing/customers/{$cdi->id}/rates";

    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates')
        ->assertJsonPath('data.uses_company_zones', true);

    $selection = ['customer_id' => $cdi->id, 'pricing_zone_id' => $zone->id, 'weight_kg' => 500];
    $quote = $this->postJson('/api/v1/pricing/quote', [...$selection, 'distance_km' => 34])->assertOk()
        ->assertJsonPath('data.zone.id', $zone->id)->assertJsonPath('data.customer_rate_id', null);
    $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods',
        'distance_total_m' => 34_000, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.pricing_zone_id', $zone->id)
        ->assertJsonPath('data.zone_pinned', true)->assertJsonPath('data.price_cents', $quote->json('data.cents'));

    $this->postJson($path, ['label' => 'Contract rate', 'amount_cents' => 495_000])->assertCreated();
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.rates')
        ->assertJsonPath('data.uses_company_zones', false);
});

it('checks rate permissions and keeps customer lookup within the company', function (): void {
    $customer = Customer::create(['name' => 'North Retail', 'contact' => 'North dispatch']);
    $other = $this->makeCompany('Other rate operator');
    $foreign = $this->asCompany($other, fn () => Customer::create(['name' => 'Other Retail', 'contact' => 'Other dispatch']));
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $foreignPath = "/api/v1/pricing/customers/{$foreign->id}/rates";
    $payload = ['label' => 'Contract rate', 'amount_cents' => 250_000];

    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $this->getJson('/api/v1/pricing/customers?per_page=100')->assertOk()
        ->assertJsonFragment(['id' => $customer->id])->assertJsonMissing(['id' => $foreign->id]);
    $this->getJson($foreignPath)->assertNotFound();
    $this->postJson($foreignPath, $payload)->assertNotFound();
    $id = $this->postJson($path, $payload)->assertCreated()->json('data.id');

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($path)->assertOk()->assertJsonPath('data.rates.0.id', $id);
    $this->putJson("{$path}/{$id}", $payload)->assertForbidden();
    $this->deleteJson("{$path}/{$id}")->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Role::Customer, 'customer_id' => $customer->id]));
    $this->getJson($path)->assertForbidden();
});

it('books a selected customer rate and preserves the snapshot when the rate card changes', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $customer = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $other = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $rate = $this->postJson($path, ['label' => 'CDO to Butuan', 'amount_cents' => 480_125])->assertCreated()->json('data.id');
    $defaultCents = $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, 'weight_kg' => 600])
        ->assertOk()->json('data.cents');
    $booking = [
        'origin' => 'CDO', 'destination' => 'Butuan', 'cargo' => 'Dry goods', 'distance_total_m' => 34_000,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(), 'customer_rate_id' => $rate,
    ];

    $dispatcher = User::factory()->create(['role' => Role::Dispatcher]);
    $admin = auth()->user();
    $this->actingAs($dispatcher);
    $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $other->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $customer->id])
        ->assertCreated()
        ->assertJsonPath('data.price_cents', 480_125)
        ->assertJsonPath('data.pricing_source', 'customer_rate')
        ->assertJsonPath('data.customer_rate_id', $rate)
        ->assertJsonPath('data.customer_rate_label', 'CDO to Butuan')
        ->assertJsonPath('data.pricing_zone_id', null)
        ->json('data.id');

    $this->actingAs($admin);
    $this->putJson("{$path}/{$rate}", ['label' => 'New rate', 'amount_cents' => 620_000])->assertOk();
    $this->deleteJson("{$path}/{$rate}")->assertNoContent();

    $this->actingAs($dispatcher);
    $this->patchJson("/api/v1/trips/{$trip}", ['weight_kg' => 600])
        ->assertOk()
        ->assertJsonPath('data.price_cents', 480_125)
        ->assertJsonPath('data.customer_rate_label', 'CDO to Butuan');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $other->id])
        ->assertOk()
        ->assertJsonPath('data.customer_rate_id', null)
        ->assertJsonPath('data.price_cents', $defaultCents)
        ->assertJsonPath('data.pricing_source', 'zone');
});

it('copies CDI bands as editable drafts while preserving every customer’s active pricing', function (): void {
    $admin = User::factory()->create(['role' => Role::Administrator]);
    $this->actingAs($admin);
    $zone = zoneCard(perKmCents: 0, perKgCents: 0);
    $bracket = $zone->brackets()->sole();
    $bracket->update(['driver_salary_cents' => 80_000, 'helper_salary_cents' => 45_000, 'allowance_cents' => 0]);
    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $fastExpress = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $eisenlink = Customer::create(['name' => 'Eisenlink', 'contact' => 'Dispatch']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $original = $cdi->rates()->sole();
    $original->update(['amount_cents' => 225_000]);
    $fastRate = $fastExpress->rates()->create(['label' => 'Butuan · 4-wheeler', 'amount_cents' => 495_000]);
    $copy = "/api/v1/pricing/customers/{$cdi->id}/rates/copy-bands";
    $fastPath = "/api/v1/pricing/customers/{$fastExpress->id}/rates";
    $quote = fn (array $data = []) => $this->postJson('/api/v1/pricing/quote', ['customer_id' => $fastExpress->id, 'distance_km' => 34, ...$data]);
    $booking = [
        'customer_id' => $fastExpress->id, 'origin' => 'Warehouse', 'destination' => 'Butuan',
        'cargo' => 'Dry goods', 'distance_total_m' => 34_000, 'weight_kg' => 500,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $fastRate->id])
        ->assertCreated()->json('data.id');

    $this->postJson($copy)->assertOk()->assertJsonPath('data.customers', 2)->assertJsonPath('data.added', 2);
    $draftId = $this->getJson($fastPath)->assertOk()
        ->assertJsonCount(1, 'data.rates')->assertJsonCount(1, 'data.draft_rates')
        ->assertJsonPath('data.draft_rates.0.amount_cents', 225_000)
        ->assertJsonPath('data.draft_rates.0.crew_rates.helper_salary_cents', 45_000)
        ->assertJsonPath('data.draft_rates.0.crew_rates.allowance_cents', 0)->json('data.draft_rates.0.id');
    $this->getJson("/api/v1/pricing/customers/{$eisenlink->id}/rates")->assertOk()
        ->assertJsonPath('data.uses_eisenlink_default', true)->assertJsonCount(1, 'data.draft_rates');
    $quote(['customer_id' => $eisenlink->id])->assertOk()
        ->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.source', 'zone');
    $quote()->assertOk()->assertJsonPath('data.customer_rate_id', $fastRate->id);
    $quote(['customer_rate_id' => $draftId])->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $draftId])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($fastPath)->assertOk()->assertJsonMissingPath('data.draft_rates');
    $this->postJson($copy)->assertForbidden();
    $this->actingAs($admin);
    $this->putJson("{$fastPath}/{$draftId}", [
        'label' => 'FastExpress reviewed band', 'amount_cents' => 240_000,
        'crew_rates' => ['helper_salary_cents' => 50_000],
    ])->assertOk()->assertJsonPath('data.crew_rates.helper_salary_cents', 50_000);
    $this->postJson($copy)->assertOk()->assertJsonPath('data.added', 0);
    $this->getJson($fastPath)->assertOk()->assertJsonPath('data.draft_rates.0.amount_cents', 240_000);
    $this->postJson("{$fastPath}/{$draftId}/publish")->assertNoContent();
    $this->getJson($fastPath)->assertOk()->assertJsonCount(2, 'data.rates')->assertJsonCount(0, 'data.draft_rates');
    $quote()->assertOk()->assertJsonPath('data.customer_rate_id', $fastRate->id);
    $quote(['customer_rate_id' => $draftId])->assertOk()->assertJsonPath('data.cents', 240_000)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 80_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 50_000);
    $this->getJson("/api/v1/trips/{$trip}")->assertOk()->assertJsonPath('data.price_cents', 495_000);
    expect($cdi->rates()->count())->toBe(1)
        ->and($original->refresh()->amount_cents)->toBe(225_000)
        ->and($bracket->refresh()->helper_salary_cents)->toBe(45_000);
});

it('returns to company pricing while preserving previously booked customer rates', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $zone = zoneCard(baseCents: 400_000, perKmCents: 0, perKgCents: 0);
    $zone->brackets()->update(['driver_salary_cents' => 100_000, 'helper_salary_cents' => 85_000, 'allowance_cents' => 60_000]);
    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $customer = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $rate = $customer->rates()->create(['label' => 'Butuan fixed rate', 'amount_cents' => 495_000]);
    $booking = [
        'customer_id' => $customer->id, 'origin' => 'Cagayan warehouse', 'destination' => 'Butuan',
        'cargo' => 'Dry goods', 'distance_total_m' => 34_000, 'weight_kg' => 500,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $booked = $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $rate->id])
        ->assertCreated()->assertJsonPath('data.price_cents', 495_000)->json('data.id');

    config(['cargo.customer_pricing_enabled' => false]);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.customer_pricing_enabled', false);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'distance_km' => 34])
        ->assertOk()->assertJsonPath('data.cents', 400_000)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 100_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 85_000);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'customer_rate_id' => $rate->id, 'distance_km' => 34])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $rate->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'pricing_zone_id' => $zone->id])
        ->assertCreated()->assertJsonPath('data.price_cents', 400_000)
        ->assertJsonPath('data.allowance_cents', 60_000)
        ->assertJsonPath('data.customer_rate_id', null);

    $this->patchJson("/api/v1/trips/{$booked}", ['cargo' => 'Boxes'])
        ->assertOk()->assertJsonPath('data.price_cents', 495_000)->assertJsonPath('data.customer_rate_id', $rate->id);
    $this->patchJson("/api/v1/trips/{$booked}", ['pricing_zone_id' => $zone->id, 'customer_rate_id' => null])
        ->assertOk()->assertJsonPath('data.price_cents', 400_000)->assertJsonPath('data.customer_rate_id', null);
    expect($customer->rates()->sole()->amount_cents)->toBe(495_000);
});
