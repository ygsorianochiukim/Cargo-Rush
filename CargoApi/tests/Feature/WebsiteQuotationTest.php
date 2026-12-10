<?php

declare(strict_types=1);

use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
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
    Http::fake(['https://routing.example.test/*' => Http::response([
        'routes' => [['summary' => ['distance' => 41_250]]],
    ])]);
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
