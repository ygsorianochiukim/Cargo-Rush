<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\PublishedRateBook;
use App\Domain\Shared\Enums\Role;
use Database\Seeders\Road2GoRateBookSeeder;

it('seeds the published rate book once and keeps the distance and customer records intact', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $customer = Customer::create(['name' => 'Contract shipper', 'contact' => 'Dispatch']);
    $customerRate = $customer->rates()->create(['label' => 'Contract rate', 'amount_cents' => 260000]);
    $tripQuote = fn () => $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, 'weight_kg' => 500]);
    $previous = $tripQuote()->assertOk()->json('data.cents');

    $this->getJson('/api/v1/pricing/published')->assertOk()
        ->assertJsonPath('data.default_source', 'distance')->assertJsonPath('data.catalog', null);
    $this->putJson('/api/v1/pricing/published/settings', ['default_source' => 'published'])
        ->assertUnprocessable()->assertJsonValidationErrors('default_source');

    $this->seed(Road2GoRateBookSeeder::class);
    $this->seed(Road2GoRateBookSeeder::class);

    expect(PublishedRateBook::query()->count())->toBe(1);
    $book = $this->getJson('/api/v1/pricing/published')->assertOk()
        ->assertJsonPath('data.default_source', 'published')->assertJsonPath('data.catalog.id', 'road2go-2026')
        ->json('data.catalog.rates');
    expect(array_sum(array_map('count', $book)))->toBe(687);
    expect(collect($book['general'])->firstWhere('id', 'cebu-visayas'))->toMatchArray([
        'minimum' => 1200, 'unitRate' => 60, 'bulkRate' => 45,
    ]);
    $tripQuote()->assertOk()->assertJsonPath('data.cents', $previous);
    $this->getJson("/api/v1/pricing/customers/{$customer->id}/rates")->assertOk()
        ->assertJsonPath('data.rates.0.id', $customerRate->id)->assertJsonPath('data.rates.0.amount_cents', 260000);
});

it('only allows pricing managers to change their company quotation default', function (): void {
    $this->seed(Road2GoRateBookSeeder::class);
    $administrator = User::factory()->create(['role' => Role::Administrator]);
    $other = $this->makeCompany('Other freight company');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator]));
    $path = '/api/v1/pricing/published/settings';

    $this->actingAs($administrator)->putJson($path, ['default_source' => 'distance'])->assertOk()
        ->assertJsonPath('data.default_source', 'distance');
    $this->seed(Road2GoRateBookSeeder::class);
    $this->getJson('/api/v1/pricing/published')->assertOk()->assertJsonPath('data.default_source', 'distance');
    $this->actingAs($otherAdmin)->getJson($path)->assertOk()->assertJsonPath('data.default_source', 'published');

    $dispatcher = User::factory()->create(['role' => Role::Dispatcher, 'company_id' => $administrator->company_id]);
    $this->actingAs($dispatcher)->getJson('/api/v1/pricing/published')->assertOk()
        ->assertJsonPath('data.default_source', 'distance');
    $this->putJson($path, ['default_source' => 'published'])->assertForbidden();
});
