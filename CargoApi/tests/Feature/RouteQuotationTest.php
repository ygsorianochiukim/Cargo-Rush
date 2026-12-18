<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use Database\Seeders\CargorushRouteQuotationRateSeeder;
use Database\Seeders\TruckSizeSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('downloads a branded portal estimate without creating a customer quotation record', function (): void {
    $portal = $this->makeCompany('Cargorush Trucking Services', 'pdf-quotation-carrier');
    $portal->update(['vat_registered' => true, 'vat_rate_bp' => 1200]);
    config(['cargo.quotations.company_code' => $portal->code]);
    $path = '/api/v1/quotations/document.pdf';
    $leadCount = MarketingLead::acrossCompanies()->count();
    $estimate = [
        'mode' => 'truck', 'saved_id' => 'e936ec28-8362-4921-9910-f77b103f1e8f',
        'saved_at' => '2026-12-18T08:00:00.000Z', 'service' => 'Route trucking',
        'route' => 'Garage to Warehouse', 'shipment' => 'Standard truck', 'customer' => 'Example Customer',
        'pickup' => 'Garage', 'dropoffs' => ['East dock', 'Warehouse'], 'route_metres' => 15250,
        'route_pins' => [['lat' => 8.50, 'lng' => 124.59], ['lat' => 8.45, 'lng' => 124.63], ['lat' => 8.23, 'lng' => 124.24]],
        'lines' => [['label' => 'Road distance charge', 'cents' => 112000, 'basis' => 'Per-kilometre price']],
        'vat_cents' => 0, 'notes' => [],
    ];

    $response = $this->postJson($path, $estimate)->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('EST-E936EC28-8362-4921-9910-F77B103F1E8F.pdf');
    expect($response->getContent())->toStartWith('%PDF');
    expect(MarketingLead::acrossCompanies()->count())->toBe($leadCount);

    $this->postJson($path, [...$estimate, 'route_pins' => [['lat' => 100, 'lng' => 0]]])
        ->assertUnprocessable()->assertJsonValidationErrors('route_pins.0.lat');
});

it('seeds the CargoRush route defaults without overwriting saved rates or touching other companies', function (): void {
    $company = Company::query()->where('code', 'cargorush-trucking-services')->first()
        ?? $this->makeCompany('Cargorush Trucking Services', 'cargorush-trucking-services');
    $other = $this->makeCompany('Other carrier with standard fleet');
    $foreign = $this->asCompany($other, fn () => TruckSize::create(['key' => 'small-truck', 'name' => 'Small Truck', 'cbm' => 17]));
    $reference = ['small-truck' => 6449, 'standard-truck' => 9221, '10-wheeler' => 17784];

    $this->asCompany($company, fn () => $this->seed(TruckSizeSeeder::class));
    $rates = fn () => TruckSize::acrossCompanies()->where('company_id', $company->id)
        ->whereIn('key', array_keys($reference))->pluck('quotation_per_km_cents', 'key')->all();

    $this->seed(CargorushRouteQuotationRateSeeder::class);
    expect($rates())->toMatchArray($reference);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonCount(3, 'data.truck_sizes');

    TruckSize::acrossCompanies()->where('company_id', $company->id)
        ->where('key', 'standard-truck')->update(['quotation_per_km_cents' => 9500]);
    $this->seed(CargorushRouteQuotationRateSeeder::class);
    expect($rates())->toMatchArray([...$reference, 'standard-truck' => 9500]);
    expect($foreign->fresh()->quotation_per_km_cents)->toBeNull();
});

it('defaults to the company pin and saves a different per-kilometre rate for each truck size', function (): void {
    $company = $this->makeCompany('Route test carrier');
    $admin = User::factory()->create(['role' => Role::Administrator, 'company_id' => $company->id]);
    $company->update(['latitude' => 8.5006482, 'longitude' => 124.5928829]);
    [$small, $large] = $this->asCompany($company, fn () => [
        TruckSize::create(['key' => 'small-17-test', 'name' => 'Small Truck', 'cbm' => 17]),
        TruckSize::create(['key' => 'large-54-test', 'name' => '10 Wheeler', 'cbm' => 54]),
    ]);
    $other = $this->makeCompany('Other freight company');
    $foreign = $this->asCompany($other, fn () => TruckSize::create(['key' => 'small-truck', 'name' => 'Small Truck', 'cbm' => 17]));
    $path = '/api/v1/pricing/route-quotation';

    $this->actingAs($admin)->getJson($path)->assertOk()
        ->assertJsonPath('data.origin', ['place' => $company->name, 'lat' => 8.5006482, 'lng' => 124.5928829])
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', null)
        ->assertJsonCount(2, 'data.truck_sizes');

    $this->putJson($path, ['rates' => [
        ['id' => $small->id, 'quotation_per_km_cents' => 3550],
        ['id' => $large->id, 'quotation_per_km_cents' => 6700],
    ]])->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 3550)
        ->assertJsonPath('data.truck_sizes.1.quotation_per_km_cents', 6700);
    $this->getJson('/api/v1/pricing/published')->assertOk()->assertJsonPath('data.default_source', 'per-km');

    $this->putJson($path, ['rates' => [
        ['id' => $small->id, 'quotation_per_km_cents' => null],
        ['id' => $foreign->id, 'quotation_per_km_cents' => 6000],
    ]])->assertUnprocessable()->assertJsonValidationErrors('rates');
    $this->getJson($path)->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 3550);

    $this->putJson($path, ['rates' => [['id' => $small->id, 'quotation_per_km_cents' => null]]])->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', null)
        ->assertJsonPath('data.truck_sizes.1.quotation_per_km_cents', 6700);

    $dispatcher = User::factory()->create(['role' => Role::Dispatcher, 'company_id' => $company->id]);
    $this->actingAs($dispatcher)->getJson($path)->assertOk();
    $this->putJson($path, ['rates' => [['id' => $large->id, 'quotation_per_km_cents' => 100]]])->assertForbidden();
});

it('measures the road route through ordered pins and never produces a straight-line distance', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $path = '/api/v1/pricing/route-quotation/route';
    $stops = [['lat' => 8.50, 'lng' => 124.59], ['lat' => 8.45, 'lng' => 124.63], ['lat' => 8.23, 'lng' => 124.24]];
    $coordinates = [[124.59, 8.5], [124.63, 8.45], [124.24, 8.23]];
    config(['cargo.routing.ors_key' => 'test-key']);
    Http::fake(['api.heigit.org/openrouteservice/*' => Http::response([
        'features' => [[
            'properties' => ['summary' => ['distance' => 105823]],
            'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
        ]],
    ])]);

    $this->postJson($path, ['stops' => $stops])->assertOk()
        ->assertJsonPath('data.route.metres', 105823)
        ->assertJsonPath('data.route.path', $stops);
    Http::assertSent(fn (Request $request) => $request['coordinates'] === $coordinates
        && str_ends_with($request->url(), '/driving-hgv/geojson'));
    $this->postJson($path, ['stops' => [$stops[0], $stops[0]]])
        ->assertUnprocessable()->assertJsonValidationErrors('stops');

    config(['cargo.routing.ors_key' => '']);
    $this->postJson($path, ['stops' => $stops])->assertOk()->assertJsonPath('data.route', null);
    Http::assertSentCount(1);
});

it('serves only the configured public carrier pin and active priced truck sizes without a session', function (): void {
    $portal = $this->makeCompany('Cargorush Trucking Services', 'portal-quotation-carrier');
    $portal->update(['latitude' => 8.5, 'longitude' => 124.59]);
    $other = $this->makeCompany('Private carrier');
    config(['cargo.quotations.company_code' => $portal->code]);
    $this->asCompany($other, function (): void {
        TruckSize::create(['key' => 'private-rate', 'name' => 'Private carrier rate', 'cbm' => 90])
            ->forceFill(['quotation_per_km_cents' => 9900])->save();
    });
    $this->asCompany($portal, function (): void {
        TruckSize::create(['key' => 'priced', 'name' => 'Small Truck', 'cbm' => 17])
            ->forceFill(['quotation_per_km_cents' => 3500])->save();
        TruckSize::create(['key' => 'unpriced', 'name' => 'Unpriced Truck', 'cbm' => 28]);
        TruckSize::create(['key' => 'inactive', 'name' => 'Inactive Truck', 'cbm' => 54, 'status' => StatusValue::Inactive])
            ->forceFill(['quotation_per_km_cents' => 7000])->save();
    });

    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.origin.place', 'Cargorush Trucking Services')
        ->assertJsonPath('data.origin.lat', 8.5)
        ->assertJsonCount(1, 'data.truck_sizes')
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 3500);
    $this->putJson('/api/v1/pricing/route-quotation', ['rates' => []])->assertUnauthorized();

    config(['cargo.routing.ors_key' => '']);
    $this->postJson('/api/v1/quotations/road-route', [
        'stops' => [['lat' => 8.5, 'lng' => 124.59], ['lat' => 8.45, 'lng' => 124.63]],
    ])->assertOk()->assertJsonPath('data.route', null);
    $this->postJson('/api/v1/quotations/road-route', ['stops' => []])->assertUnprocessable();
});

it('restricts the portal rate editor to pricing managers of the public carrier', function (): void {
    $portal = $this->makeCompany('Public route carrier');
    $other = $this->makeCompany('Another route carrier');
    config(['cargo.quotations.company_code' => $portal->code]);
    $manager = User::factory()->create(['role' => Role::Administrator, 'company_id' => $portal->id]);
    $dispatcher = User::factory()->create(['role' => Role::Dispatcher, 'company_id' => $portal->id]);
    $otherManager = User::factory()->create(['role' => Role::Administrator, 'company_id' => $other->id]);
    $truck = $this->asCompany($portal, fn () => TruckSize::create(['key' => 'portal-small', 'name' => 'Small Truck', 'cbm' => 17]));
    $path = '/api/v1/quotations/settings';
    $changes = ['rates' => [['id' => $truck->id, 'quotation_per_km_cents' => 7000]]];

    $this->getJson($path)->assertUnauthorized();
    $this->putJson($path, $changes)->assertUnauthorized();

    $this->actingAs($dispatcher)->getJson($path)->assertForbidden();
    $this->putJson($path, $changes)->assertForbidden();
    $this->actingAs($otherManager)->getJson($path)->assertForbidden();
    $this->putJson($path, $changes)->assertForbidden();

    $this->actingAs($manager)->getJson($path)->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', null);
    $this->putJson($path, $changes)->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 7000);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 7000);
});
