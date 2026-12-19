<?php

declare(strict_types=1);

use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Services\FreightChargeSchedule;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'website-test-secret',
        'services.marketing.website_quotation_mailer' => 'smtp',
        'services.marketing.website_quotation_bounds' => '6,122,10,127',
        'cargo.routing.ors_key' => 'test-routing-key',
        'cargo.routing.ors_url' => 'https://routing.example.test',
    ]);
    $this->company->update(['vat_registered' => true, 'vat_rate_bp' => 1200, 'prices_include_vat' => false]);
    $this->transport = new ArrayTransport;
    Mail::extend('smtp', fn () => $this->transport);
    Http::fake([
        'https://routing.example.test/*/geojson' => Http::response([
            'features' => [[
                'properties' => ['summary' => ['distance' => 41_250]],
                'geometry' => ['type' => 'LineString', 'coordinates' => [[124.65, 8.48], [124.71, 8.39], [124.86, 8.35]]],
            ]],
        ]),
        'https://routing.example.test/*' => Http::response(['routes' => [['summary' => ['distance' => 41_250]]]]),
    ]);
    $zone = PricingZone::create([
        'name' => 'Regional', 'code' => 'REG', 'min_km' => 0, 'max_km' => 100, 'status' => 'active',
    ]);
    foreach ([['Small', 10, 2000, 200_000], ['Box truck', 28, 4000, 400_000], ['Wing van', 54, 9000, 800_000]] as $i => [$name, $cbm, $capacity, $base]) {
        $category = TruckCategory::create(['name' => $name, 'key' => "class-{$i}", 'status' => 'active']);
        $size = TruckSize::create(['name' => "{$cbm} CBM", 'key' => "size-{$i}", 'cbm' => $cbm, 'status' => 'active']);
        PricingBracket::create([
            'zone_id' => $zone->id, 'truck_size_id' => $size->id, 'truck_category_id' => $category->id,
            'label' => $name, 'base_cents' => $base, 'position' => $i,
        ]);
        Vehicle::create([
            'plate' => "TEST-{$i}", 'model' => $name, 'registration_no' => "REG-{$i}",
            'status' => 'available', 'capacity_kg' => $capacity,
            'truck_category_id' => $category->id, 'truck_size_id' => $size->id,
        ]);
    }

    $this->url = '/api/v1/marketing/webhooks/';
    $this->headers = ['Authorization' => 'Bearer website-test-secret'];
    $this->shipment = [
        'name' => 'Ana Del Rosario', 'company' => 'Trade Foods',
        'email' => 'ana@example.test', 'phone' => '+639171234567',
        'origin' => ['lat' => 8.48, 'lng' => 124.65],
        'destination' => ['lat' => 8.35, 'lng' => 124.86],
        'pickup' => 'Cagayan de Oro', 'dropoff' => 'Bukidnon',
        'service' => 'Freight Hauling', 'cargo' => 'Palletised dry goods',
        'weight_kg' => 2500, 'volume_cbm' => 12,
    ];
});

it('uses the selected truck’s saved route tiers and conditional charges without adding zone fees or VAT twice', function (): void {
    $size = TruckSize::where('key', 'size-0')->firstOrFail();
    $size->update([
        'quotation_pricing_mode' => 'combined',
        'quotation_weight_tier' => ['included_grams' => 15_000, 'base_cents' => 150_000, 'per_kg_cents' => 4500],
        'quotation_distance_tier' => ['included_metres' => 15_000, 'base_cents' => 12_000],
        'quotation_per_km_cents' => 12_000,
    ]);
    $this->company->forceFill(['quote_additional_drop_cents' => 4000, 'trucking_charge_overrides' => [
        "truck_{$size->id}_wait" => 42_000, "truck_{$size->id}_cluster" => 56_000,
        "truck_{$size->id}_demurrage" => 4500,
    ]])->saveOrFail();
    $basis = ['pricing_basis' => 'route'];
    $vehicle = $this->postJson($this->url.'quotation-catalog', $basis, $this->headers)
        ->assertOk()->assertJsonCount(1, 'data.vehicles')->json('data.vehicles.0');
    expect($vehicle['rate_summary'])->toContain('₱1,500.00 up to 15 kg', '₱120.00 up to 15 km');
    $request = [
        ...$this->shipment, ...$basis, 'weight_kg' => 75, 'distance_m' => 66_404, 'volume_cbm' => 5,
        'truck_category_id' => $vehicle['truck_category_id'], 'truck_size_id' => $size->id,
        'intermediate_stops' => [['lat' => 8.41, 'lng' => 124.69]],
    ];
    $url = $this->url.'quotation-estimate';
    $quote = $this->postJson($url, $request, $this->headers)->assertOk()
        ->assertJsonPath('data.option.total_cents', 1_048_848)
        ->assertJsonPath('data.option.vat_cents', 112_377)
        ->assertJsonPath('data.option.pricing_km', 66.404)->json('data.option');
    expect(array_column($quote['lines'], 'cents'))->toBe([150_000, 270_000, 12_000, 616_848]);
    $groups = collect($quote['additional_charges'])->keyBy('title');
    $chargesUrl = $this->url.'quotation-charges';
    $selection = ['mode' => 'truck', 'truck_size_id' => $size->id];
    $this->postJson($chargesUrl, $selection, $this->headers)->assertOk()
        ->assertJsonPath('data', $quote['additional_charges']);
    $waiting = $groups['Waiting time and demurrage'];
    expect($waiting)->not->toHaveKey('fields')
        ->and($waiting['terms'])->toHaveCount(1)
        ->and($waiting['terms'][0]['charges'][0]['rate'])->toContain('420.00')
        ->and($waiting['terms'][0]['charges'][1]['freight_bp'])->toBe(4500)
        ->and($groups['Extra delivery stops']['terms'][0]['charges'][0]['rate'])->toContain('560.00');
    $this->postJson($url, [...$request, 'distance_m' => 15_000, 'weight_kg' => 15], $this->headers)
        ->assertJsonCount(2, 'data.option.lines')->assertJsonPath('data.option.total_cents', 162_000);
    $this->postJson($url, [...$request, 'distance_m' => 15_001, 'weight_kg' => 15.001], $this->headers)
        ->assertJsonPath('data.option.total_cents', 162_017);
    $this->postJson($url, [...$request, 'weight_kg' => 2000.001], $this->headers)->assertJsonPath('data.option', null);
    $this->postJson($url, [...$request, 'weight_kg' => 15.0001], $this->headers)->assertUnprocessable();
    $size->update(['quotation_pricing_mode' => 'hidden']);
    $this->postJson($chargesUrl, $selection, $this->headers)->assertNotFound();
    $this->postJson($url, $request, $this->headers)->assertJsonPath('data.option', null);
});

it('shows service charges before an estimate without exposing settings or unrelated trucks', function (): void {
    $url = $this->url.'quotation-charges';
    $this->postJson($url, ['mode' => 'truck'])->assertForbidden();
    $this->postJson($url, ['mode' => 'unknown'], $this->headers)->assertUnprocessable();
    TruckSize::where('key', 'size-0')->update(['quotation_per_km_cents' => 12_000]);
    $common = $this->postJson($url, ['mode' => 'truck'], $this->headers)->assertOk()->json('data');
    expect($common[0])->not->toHaveKey('fields')
        ->and($common[0]['terms'][0]['charges'][0]['rate'])->toContain('per worker')
        ->and(json_encode($common))->not->toContain('10 CBM', 'Waiting time and demurrage');
    foreach (['air', 'land', 'sea'] as $mode) {
        $groups = $this->postJson($url, ['mode' => $mode], $this->headers)->assertOk()->json('data');
        expect($groups)->toBe(FreightChargeSchedule::forMode($mode, $this->company));
    }
});

it('automatically selects an eligible route truck and refreshes its saved prices', function (): void {
    $size = TruckSize::where('key', 'size-1')->firstOrFail();
    $size->update(['quotation_pricing_mode' => 'distance', 'quotation_per_km_cents' => 15_000]);
    $request = [...$this->shipment, 'pricing_basis' => 'route', 'distance_m' => 41_251];
    $url = $this->url.'quotation-estimate';
    $this->postJson($url, $request, $this->headers)->assertOk()
        ->assertJsonPath('data.option.total_cents', 618_765)
        ->assertJsonPath('data.option.truck_size_id', $size->id)
        ->assertJsonPath('data.option.additional_charges.1.terms.0.charges.0.rate', 'Confirm rate before dispatch');
    $size->update(['quotation_pricing_mode' => 'weight',
        'quotation_weight_tier' => ['included_grams' => 2_499_500, 'base_cents' => 10_000, 'per_kg_cents' => 101]]);
    $this->postJson($url, $request, $this->headers)->assertJsonPath('data.option.total_cents', 10_051);
    $this->postJson($url, [...$request, 'destination' => ['lat' => 14, 'lng' => 121]], $this->headers)
        ->assertJsonPath('data.reason', 'outside_coverage');
});

it('prices suitable trucks and emails the selected PDF once on retry', function (): void {
    PricingZone::where('code', 'REG')->update(['min_km' => 42]);
    $pins = array_intersect_key($this->shipment, array_flip(['origin', 'destination']));
    $this->postJson($this->url.'quotation-distance', $pins)->assertForbidden();
    config(['services.marketing.website_quotation_mailer' => null]);
    $this->postJson($this->url.'quotation-distance', $pins, $this->headers)
        ->assertOk()->assertJsonPath('data.distance_m', 41_250);
    config(['services.marketing.website_quotation_mailer' => 'smtp']);
    $this->postJson($this->url.'quotation-options', $this->shipment)->assertForbidden();
    $quote = $this->postJson($this->url.'quotation-options', [...$this->shipment, 'distance_m' => 5], $this->headers)
        ->assertOk()->assertJsonPath('data.distance_m', 41_250)->assertJsonCount(2, 'data.options')
        ->assertJsonPath('data.options.0.net_cents', 400_000)
        ->assertJsonPath('data.options.0.total_cents', 448_000)
        ->assertJsonPath('data.options.1.total_cents', 896_000)->json('data');
    Http::assertSentCount(1);
    $this->postJson($this->url.'quotation-email', ['id' => $quote['id'], 'option' => Str::uuid()->toString()], $this->headers)
        ->assertUnprocessable();

    $selected = ['id' => $quote['id'], 'option' => $quote['options'][1]['id']];
    $reference = $this->postJson($this->url.'quotation-email', $selected, $this->headers)
        ->assertOk()->json('data.reference');
    $this->postJson($this->url.'quotation-email', $selected, $this->headers)
        ->assertOk()->assertJsonPath('data.reference', $reference);
    $this->postJson($this->url.'quotation-email', [...$selected, 'option' => $quote['options'][0]['id']], $this->headers)
        ->assertConflict();

    expect($this->transport->messages())->toHaveCount(1);
    $email = $this->transport->messages()->first()->getOriginalMessage();
    $attachment = $email->getAttachments()[0];
    expect($email->getTo()[0]->getAddress())->toBe('ana@example.test')
        ->and($attachment->getFilename())->toBe($reference.'.pdf')
        ->and($attachment->getBody())->toStartWith('%PDF');
    expect(MarketingLead::where('reference', $reference)->sole()->notes)->toContain('Wing van', 'PHP 8,960.00');
    $lead = MarketingLead::where('reference', $reference)->sole();
    expect($lead->quote_details['fields']['Vehicle class'])->toContain('Wing van')
        ->and($lead->quote_details['estimate_cents'])->toBe(896_000)
        ->and($lead->quote_delivery['revision'])->toBe(0);
});

it('leaves estimates and routes outside coverage for review and rejects expired options', function (): void {
    $outside = [...$this->shipment, 'destination' => ['lat' => 14, 'lng' => 121]];
    $this->postJson($this->url.'quotation-options', $outside, $this->headers)
        ->assertOk()->assertJsonPath('data.options', []);
    Http::assertNothingSent();

    config(['cargo.routing.ors_key' => '']);
    $this->postJson($this->url.'quotation-distance', [
        'origin' => $this->shipment['origin'],
        'destination' => $this->shipment['destination'],
    ], $this->headers)->assertOk()->assertJsonPath('data.distance_m', null);
    $this->postJson($this->url.'quotation-options', $this->shipment, $this->headers)
        ->assertOk()->assertJsonPath('data.options', []);

    config(['cargo.routing.ors_key' => 'test-routing-key']);
    $quote = $this->postJson($this->url.'quotation-options', $this->shipment, $this->headers)->assertOk()->json('data');
    $this->travel(16)->minutes();
    $this->postJson($this->url.'quotation-email', [
        'id' => $quote['id'], 'option' => $quote['options'][0]['id'],
    ], $this->headers)->assertGone();
    expect($this->transport->messages())->toBeEmpty();
});

it('provides the road path and prefers the Dry Goods zone when no class is selected', function (): void {
    $dryGoods = TruckCategory::where('key', 'class-2')->firstOrFail();
    $dryGoods->update(['key' => 'dry-goods', 'name' => 'Dry Goods']);
    $zone = PricingZone::create([
        'name' => 'Zone B', 'code' => 'B', 'min_km' => 42, 'max_km' => 81, 'status' => 'active',
        'truck_category_id' => $dryGoods->id,
    ]);
    PricingBracket::where('truck_category_id', $dryGoods->id)->update(['zone_id' => $zone->id]);

    $zoneUrl = $this->url.'quotation-zone';
    $this->postJson($zoneUrl, ['distance_m' => 41_250])->assertForbidden();
    $this->postJson($zoneUrl, ['distance_m' => 41_250], $this->headers)->assertOk()
        ->assertJsonPath('data.zone', ['name' => 'Zone B', 'band' => $zone->band(), 'pricing_km' => 42]);
    $this->postJson($zoneUrl, ['distance_m' => 41_000], $this->headers)->assertOk()
        ->assertJsonPath('data.zone', null);

    $pins = array_intersect_key($this->shipment, array_flip(['origin', 'destination']));
    $this->postJson($this->url.'quotation-distance', [...$pins, 'include_path' => true], $this->headers)
        ->assertOk()->assertJsonPath('data.distance_m', 41_250)
        ->assertJsonPath('data.path.1', ['lat' => 8.39, 'lng' => 124.71]);
    $this->postJson($this->url.'quotation-estimate', [...$this->shipment, 'distance_m' => 41_250], $this->headers)
        ->assertOk()->assertJsonPath('data.option.zone_name', 'Zone B')
        ->assertJsonPath('data.option.truck_category_key', 'dry-goods');

    $box = Vehicle::where('plate', 'TEST-1')->firstOrFail();
    $this->postJson($this->url.'quotation-estimate', [
        ...$this->shipment, 'distance_m' => 41_250,
        'truck_category_id' => $box->truck_category_id, 'truck_size_id' => $box->truck_size_id,
    ], $this->headers)->assertOk()->assertJsonPath('data.option.zone_name', 'Regional');
    Http::assertSentCount(1);
});

it('publishes available vehicle classes and prices the class in the matching distance zone without a mailer', function (): void {
    config(['services.marketing.website_quotation_mailer' => null]);
    PricingZone::where('code', 'REG')->update(['min_km' => 335, 'max_km' => 400]);
    $this->postJson($this->url.'quotation-catalog')->assertForbidden();
    $catalog = $this->postJson($this->url.'quotation-catalog', [], $this->headers)
        ->assertOk()->assertJsonCount(3, 'data.vehicles')->json('data.vehicles');
    $box = collect($catalog)->firstWhere('label', 'Box truck / 28 CBM');
    expect($box)->not->toHaveKey('plate');

    $request = [
        ...$this->shipment, 'distance_m' => 334_099,
        'truck_category_id' => $box['truck_category_id'], 'truck_size_id' => $box['truck_size_id'],
    ];
    $this->postJson($this->url.'quotation-estimate', $request)->assertForbidden();
    $this->postJson($this->url.'quotation-estimate', $request, $this->headers)->assertOk()
        ->assertJsonPath('data.option.label', 'Box truck / 28 CBM')
        ->assertJsonPath('data.option.zone_name', 'Regional')
        ->assertJsonPath('data.option.pricing_km', 335)
        ->assertJsonPath('data.option.total_cents', 448_000);
    $this->postJson($this->url.'quotation-estimate', [...$request, 'distance_m' => 334_000], $this->headers)
        ->assertOk()->assertJsonPath('data.option', null)->assertJsonPath('data.reason', 'no_zone');
    $this->postJson($this->url.'quotation-estimate', [...$request, 'weight_kg' => 4001], $this->headers)
        ->assertOk()->assertJsonPath('data.option', null)->assertJsonPath('data.reason', 'no_eligible_vehicle');
    PricingBracket::where('truck_category_id', $box['truck_category_id'])->delete();
    $this->postJson($this->url.'quotation-estimate', $request, $this->headers)
        ->assertOk()->assertJsonPath('data.option', null)->assertJsonPath('data.reason', 'no_rate');
    Http::assertNothingSent();
    expect($this->transport->messages())->toBeEmpty();
});

it('estimates the total multi-stop distance without cargo volume and checks intermediate coverage', function (): void {
    $this->company->forceFill(['quote_additional_drop_cents' => 15_000])->saveOrFail();
    PricingZone::where('code', 'REG')->update(['min_km' => 335, 'max_km' => 400]);
    $request = [
        ...$this->shipment,
        'distance_m' => 334_099,
        'intermediate_stops' => [['lat' => 8.40, 'lng' => 124.72], ['lat' => 8.37, 'lng' => 124.77]],
    ];
    unset($request['volume_cbm']);
    $this->postJson($this->url.'quotation-estimate', $request, $this->headers)->assertOk()
        ->assertJsonPath('data.option.label', 'Box truck / 28 CBM')
        ->assertJsonPath('data.option.pricing_km', 335)
        ->assertJsonPath('data.option.additional_drop_count', 2)
        ->assertJsonPath('data.option.additional_drop_cents', 30_000)
        ->assertJsonPath('data.option.total_cents', 481_600);

    $this->postJson($this->url.'quotation-estimate', [
        ...$request, 'intermediate_stops' => [['lat' => 14, 'lng' => 121]],
    ], $this->headers)->assertOk()->assertJsonPath('data.option', null)->assertJsonPath('data.reason', 'outside_coverage');
    $this->postJson($this->url.'quotation-estimate', [
        ...$request, 'intermediate_stops' => [['lat' => 9]],
    ], $this->headers)->assertUnprocessable();
});
