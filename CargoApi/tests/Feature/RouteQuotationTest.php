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
use Illuminate\Support\Facades\View;

it('saves trucking notations for the portal company and passes the configured terms to Print pricing', function (): void {
    $company = $this->makeCompany('Trucking charge settings carrier');
    $this->asCompany($company, fn () => TruckSize::create(['key' => 'small-truck', 'name' => 'Small Truck', 'cbm' => 17, 'quotation_per_km_cents' => 12000]));
    $other = $this->makeCompany('Other trucking charge settings carrier');
    config(['cargo.quotations.company_code' => $company->code]);
    $admin = User::factory()->create(['role' => Role::Administrator, 'company_id' => $company->id]);
    $otherAdmin = User::factory()->create(['role' => Role::Administrator, 'company_id' => $other->id]);
    $settings = '/api/v1/quotations/settings';
    $path = "$settings/trucking-charges";

    $this->putJson($path, ['values' => ['mano' => 125_000]])->assertUnauthorized();
    $this->actingAs($otherAdmin)->putJson($path, ['values' => ['mano' => 125_000]])->assertForbidden();
    $this->actingAs($admin)->getJson($settings)->assertOk()
        ->assertJsonPath('data.trucking_charges.0.fields.0.value', 100_000);
    $this->putJson($path, ['values' => ['invalid' => 1]])->assertJsonValidationErrors('values');
    $this->putJson($path, ['values' => ['late_cancel' => 10_001]])->assertJsonValidationErrors('values.late_cancel');
    $this->putJson($path, ['values' => ['mano' => 125_000]])->assertOk()
        ->assertJsonPath('data.0.terms.0.charges.0.rate', 'PHP 1,250.00 per worker');
    $this->putJson($path, ['values' => ['late_cancel' => 8000]])->assertOk()
        ->assertJsonPath('data.0.fields.0.value', 125_000)
        ->assertJsonPath('data.6.terms.0.charges.0.rate', '80% of the freight charge');
    expect($other->fresh()->trucking_charge_overrides)->toBeNull();

    $data = [];
    View::composer('pricing.freight-document', function ($view) use (&$data): void {
        $data = $view->getData();
    });
    $document = $this->get('/api/v1/quotations/trucking-rate-card.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($document->getContent())->toStartWith('%PDF');
    expect($data['additionalCharges'][0]['fields'][0]['value'])->toBe(125_000);
    expect($data['additionalCharges'][6]['terms'][0]['charges'][0]['rate'])->toBe('80% of the freight charge');
    $this->getJson('/api/v1/quotations/trucking-charges')->assertOk()
        ->assertJsonPath('data.0.terms.0.charges.0.rate', 'PHP 1,250.00 per worker')->assertJsonMissingPath('data.0.fields');
});

it('shows only the selected truck and shared charges without filtering the rate card', function (): void {
    $company = $this->makeCompany('Truck schedule carrier');
    $this->asCompany($company, function (): void {
        foreach (['Small Truck' => 17, 'Standard Truck' => 28, '10 Wheeler' => 54] as $name => $cbm) {
            TruckSize::create(['key' => "truck-$cbm", 'name' => $name, 'cbm' => $cbm, 'quotation_per_km_cents' => 12000]);
        }
    });
    config(['cargo.quotations.company_code' => $company->code]);
    $path = '/api/v1/quotations/trucking-charges';
    $this->getJson($path.'?truck_name=L300')->assertOk()
        ->assertJsonCount(1, 'data.1.terms')->assertJsonPath('data.1.terms.0.label', 'L300')
        ->assertJsonPath('data.2.terms.0.charges.0.rate', 'PHP 450.00 per stop')
        ->assertJsonPath('data.2.terms.1.label', 'Remote or out-of-way stop');
    $this->getJson($path.'?truck_name=10%20Wheeler')->assertOk()
        ->assertJsonCount(1, 'data.1.terms')->assertJsonPath('data.1.terms.0.label', '10 Wheeler')
        ->assertJsonPath('data.1.terms.0.charges.0.rate', '50% of the trucking rate')
        ->assertJsonPath('data.2.terms.0.charges.0.rate', 'Confirm rate before dispatch');
    $this->getJson($path.'?truck_name=Custom%20Van')->assertOk()
        ->assertJsonCount(1, 'data.1.terms')->assertJsonPath('data.1.terms.0.label', 'Custom Van')
        ->assertJsonPath('data.1.terms.0.charges.0.rate', 'Confirm rate before dispatch')
        ->assertJsonPath('data.0.terms.0.label', 'Handling labor (mano)')
        ->assertJsonPath('data.6.title', 'Cancellations');
    $all = $this->getJson($path)->assertOk()->assertJsonCount(3, 'data.1.terms')->assertJsonCount(4, 'data.2.terms');
    expect(array_column($all->json('data.1.terms'), 'label'))->toBe(['Small Truck', 'Standard Truck', '10 Wheeler']);
    expect(array_column($all->json('data.2.terms'), 'label'))->toBe(['Small Truck', 'Standard Truck', '10 Wheeler', 'Remote or out-of-way stop']);
});

it('keeps additional charges tied to active vehicle IDs and isolated between trucks and companies', function (): void {
    $company = $this->makeCompany('Fleet charges');
    $other = $this->makeCompany('Other fleet charges');
    config(['cargo.quotations.company_code' => $company->code]);
    $admin = User::factory()->create(['role' => Role::Administrator, 'company_id' => $company->id]);
    $small = $this->asCompany($company, fn () => TruckSize::create(['key' => 'small', 'name' => 'Small Truck', 'cbm' => 17, 'quotation_per_km_cents' => 12000]));
    $foreign = $this->asCompany($other, fn () => TruckSize::create(['key' => 'other', 'name' => 'Foreign', 'cbm' => 17]));
    $settings = '/api/v1/quotations/settings';
    $path = "$settings/trucking-charges";
    $editor = $this->actingAs($admin)->getJson($settings)->assertOk()
        ->assertJsonPath('data.trucking_charges.1.terms.0.truck_id', $small->id)
        ->assertJsonPath('data.trucking_charges.1.terms.0.cbm', 17)
        ->assertJsonPath('data.trucking_charges.1.terms.0.charges.0.rate', 'Confirm rate before dispatch');
    expect(array_column($editor->json('data.trucking_charges.1.fields'), 'sample'))->toBe([9, 35000, 3, 5000, 6, 10000]);
    expect(array_column($editor->json('data.trucking_charges.1.fields'), 'value'))->toBe(array_fill(0, 6, null));
    expect(array_column($editor->json('data.trucking_charges.2.fields'), 'sample'))->toBe([45000, 70000]);
    $response = $this->putJson($settings, ['new_truck_sizes' => [
        ['name' => 'Box Truck', 'cbm' => 25, 'quotation_per_km_cents' => 8000],
    ]])->assertOk()->assertJsonPath('data.trucking_charges.1.terms.1.label', 'Box Truck')
        ->assertJsonPath('data.trucking_charges.2.terms.1.label', 'Box Truck');
    $box = $response->json('data.truck_sizes.1.id');
    $response->assertJsonPath('data.trucking_charges.1.fields.7.sample', 70000)
        ->assertJsonPath('data.trucking_charges.1.fields.7.value', null);
    $this->putJson($path, ['values' => ["truck_{$foreign->id}_wait" => 15000]])->assertJsonValidationErrors('values');
    $this->putJson($path, ['values' => ["truck_{$box}_demurrage" => 10001]])->assertJsonValidationErrors("values.truck_{$box}_demurrage");
    $this->putJson($path, ['values' => [
        "truck_{$box}_free_hours" => 5, "truck_{$box}_wait" => 82050, "truck_{$box}_cluster" => 0,
        "truck_{$small->id}_wait" => 30000,
    ]])->assertOk()->assertJsonPath('data.1.terms.0.charges.0.rate', 'PHP 300.00 per hour')
        ->assertJsonPath('data.1.terms.1.charges.0.rate', 'PHP 820.50 per hour');
    $this->getJson("/api/v1/quotations/trucking-charges?truck_size_id=$box&truck_name=Small%20Truck")->assertOk()
        ->assertJsonCount(1, 'data.1.terms')->assertJsonPath('data.1.terms.0.label', 'Box Truck')
        ->assertJsonPath('data.1.terms.0.charges.0.when', 'Waiting exceeds 5 hours from check-in to receiving.')
        ->assertJsonPath('data.2.terms.0.charges.0.rate', 'PHP 0.00 per stop');
    $this->putJson($path, ['values' => ["truck_{$box}_wait" => null]])->assertOk()
        ->assertJsonPath('data.1.terms.1.charges.0.rate', 'Confirm rate before dispatch')
        ->assertJsonPath('data.1.terms.0.charges.0.rate', 'PHP 300.00 per hour');
    $this->getJson("/api/v1/quotations/trucking-charges?truck_size_id=$box&provisional_rates=1")->assertOk()
        ->assertJsonPath('data.1.title', 'Waiting time and demurrage · Provisional rates')
        ->assertJsonPath('data.1.terms.0.charges.0.when', 'Waiting exceeds 5 hours from check-in to receiving.')
        ->assertJsonPath('data.1.terms.0.charges.0.rate', 'PHP 700.00 per hour for up to 3 hours')
        ->assertJsonPath('data.2.terms.0.charges.0.rate', 'PHP 0.00 per stop')
        ->assertJsonPath('data.2.terms.0.charges.1.rate', 'PHP 1,000.00 per stop');
    $this->getJson("/api/v1/quotations/trucking-charges?truck_size_id=$box")->assertOk()
        ->assertJsonPath('data.1.terms.0.charges.0.rate', 'Confirm rate before dispatch');
    expect($other->fresh()->trucking_charge_overrides)->toBeNull();
});

it('downloads a branded portal estimate without creating a customer quotation record', function (): void {
    $portal = $this->makeCompany('Cargorush Trucking Services', 'pdf-quotation-carrier');
    $portal->update(['vat_registered' => true, 'vat_rate_bp' => 1200]);
    $portal->forceFill(['trucking_charge_overrides' => ['mano' => 125_000, 'six_wait' => 90_000]])->saveOrFail();
    config(['cargo.quotations.company_code' => $portal->code]);
    $path = '/api/v1/quotations/document.pdf';
    $leadCount = MarketingLead::acrossCompanies()->count();
    $estimate = [
        'mode' => 'truck', 'saved_id' => 'e936ec28-8362-4921-9910-f77b103f1e8f',
        'saved_at' => '2026-12-18T08:00:00.000Z', 'service' => 'Route trucking',
        'route' => 'Garage to Warehouse', 'shipment' => '6 Wheeler · 28 CBM', 'customer' => 'Example Customer',
        'pickup' => 'Garage', 'dropoffs' => ['East dock', 'Warehouse'], 'route_metres' => 15250,
        'route_leg_metres' => [6250, 9000], 'route_source' => 'truck',
        'route_pricing' => ['basis' => 'distance', 'per_km_cents' => 7344],
        'route_pins' => [['lat' => 8.50, 'lng' => 124.59], ['lat' => 8.45, 'lng' => 124.63], ['lat' => 8.23, 'lng' => 124.24]],
        'lines' => [['label' => 'Road distance charge', 'cents' => 112000, 'basis' => 'Per-kilometre price']],
        'vat_cents' => 0, 'notes' => [],
    ];

    $data = [];
    View::composer('marketing.requested-quotation', function ($view) use (&$data): void {
        $data = $view->getData();
    });
    $response = $this->postJson($path, $estimate)->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('EST-E936EC28-8362-4921-9910-F77B103F1E8F.pdf');
    expect($response->getContent())->toStartWith('%PDF');
    expect(MarketingLead::acrossCompanies()->count())->toBe($leadCount);
    expect($data['pricing']['total_cents'])->toBe(112000);
    expect($data['additionalCharges'][0]['terms'][0]['charges'][0]['rate'])->toBe('PHP 1,250.00 per worker');
    expect(array_column($data['additionalCharges'][1]['terms'], 'label'))->toBe(['6 Wheeler']);
    expect($data['additionalCharges'][1]['terms'][0]['charges'])->toBe([
        ['when' => 'Waiting exceeds 9 hours from check-in to receiving.', 'rate' => 'PHP 900.00 per hour for up to 3 hours'],
        ['when' => 'Demurrage applies after more than 3 additional hours beyond the 9-hour allowance.', 'rate' => '50% of the trucking rate', 'freight_bp' => 5000],
        ['when' => 'The extended-wait rate applies at 6 additional hours.', 'rate' => '100% of the trucking rate', 'freight_bp' => 10000],
    ]);

    $this->postJson($path, [...$estimate, 'truck_name' => 'Custom Van', 'shipment' => 'Custom Van · 5 CBM'])->assertOk();
    expect(array_column($data['additionalCharges'][1]['terms'], 'label'))->toBe(['Custom Van']);
    expect($data['pricing']['total_cents'])->toBe(112000);

    $small = $this->asCompany($portal, fn () => TruckSize::create(['key' => 'small', 'name' => 'Small Truck', 'cbm' => 17, 'quotation_per_km_cents' => 12000]));
    $quoted = [...$estimate, 'truck_size_id' => $small->id, 'truck_name' => $small->name, 'shipment' => 'Small Truck · 17 CBM'];
    $this->postJson($path, [...$quoted, 'provisional_rates' => true])->assertOk();
    $html = view('marketing.requested-quotation', $data)->render();
    expect($html)->toContain('Provisional rates', '₱350.00 per hour', '₱450.00 per stop', '₱700.00 per stop', '₱560.00 at this estimate')
        ->not->toContain('Confirm rate before dispatch', '6-wheeler / refrigerated truck');
    expect($data['pricing']['total_cents'])->toBe(112000);
    $this->postJson($path, $quoted)->assertOk();
    expect($data['additionalCharges'][1]['terms'][0]['charges'][0]['rate'])->toBe('Confirm rate before dispatch');

    $this->postJson($path, [...$estimate, 'mode' => 'air'])->assertOk();
    expect($data['additionalCharges'][0]['terms'][0]['charges'][0]['rate'])->toBe('PHP 100 per consignee');
    expect($data['additionalCharges'][1]['terms'][1]['label'])->toBe('Repacking');

    $this->postJson($path, [...$estimate, 'route_pricing' => ['basis' => 'combined', 'per_km_cents' => 7344, 'included_metres' => 15000]])
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->postJson($path, [...$estimate, 'route_pins' => [['lat' => 100, 'lng' => 0]]])
        ->assertUnprocessable()->assertJsonValidationErrors('route_pins.0.lat');
});

it('prints only the public trucking rates using each vehicle’s saved pricing basis', function (): void {
    $portal = $this->makeCompany('Trucking rate card carrier');
    $portal->update(['vat_registered' => true, 'vat_rate_bp' => 1200, 'contact_email' => 'office@example.test']);
    config(['cargo.quotations.company_code' => $portal->code]);
    $distanceRate = ['quotation_per_km_cents' => 15000, 'status' => StatusValue::Active];
    $this->asCompany($portal, function () use ($distanceRate): void {
        TruckSize::create([...$distanceRate, 'key' => 'weight', 'name' => 'Small Truck', 'cbm' => 17,
            'quotation_pricing_mode' => 'weight',
            'quotation_weight_tier' => ['included_grams' => 15000, 'base_cents' => 150000, 'per_kg_cents' => 4500]]);
        TruckSize::create([...$distanceRate, 'key' => 'flat', 'name' => 'Standard Truck', 'cbm' => 28]);
        TruckSize::create([...$distanceRate, 'key' => 'tier', 'name' => '10 Wheeler', 'cbm' => 54,
            'quotation_distance_tier' => ['included_metres' => 5000, 'base_cents' => 150000]]);
        TruckSize::create([...$distanceRate, 'key' => 'combined', 'name' => 'Combined Van', 'cbm' => 60,
            'quotation_pricing_mode' => 'combined', 'quotation_distance_tier' => ['included_metres' => 15000, 'base_cents' => 12000],
            'quotation_weight_tier' => ['included_grams' => 15000, 'base_cents' => 150000, 'per_kg_cents' => 4500]]);
        TruckSize::create([...$distanceRate, 'key' => 'hidden', 'name' => 'Hidden Truck', 'cbm' => 4, 'quotation_pricing_mode' => 'hidden']);
        TruckSize::create([...$distanceRate, 'key' => 'inactive', 'name' => 'Inactive Truck', 'cbm' => 5, 'status' => StatusValue::Inactive]);
        TruckSize::create(['key' => 'unpriced', 'name' => 'Unpriced Truck', 'cbm' => 6, 'status' => StatusValue::Active]);
    });
    $other = $this->makeCompany('Different rate card carrier');
    $this->asCompany($other, fn () => TruckSize::create([...$distanceRate, 'key' => 'other', 'name' => 'Other Truck', 'cbm' => 17]));
    $data = [];
    View::composer('pricing.freight-document', function ($view) use (&$data): void {
        $data = $view->getData();
    });

    $response = $this->get('/api/v1/quotations/trucking-rate-card.pdf')->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="cargorush-trucking-rate-card.pdf"');

    expect($response->getContent())->toStartWith('%PDF');
    expect($data['company'])->toBe($portal->name);
    expect($data['email'])->toBeNull();
    expect($data['vatNote'])->toBe('VAT included in listed prices.');
    expect($data['truckRates']->all())->toBe([
        ['name' => 'Small Truck', 'cbm' => 17,
            'weight' => ['included_grams' => 15000, 'base_cents' => 150000, 'per_kg_cents' => 4500], 'distance' => null],
        ['name' => 'Standard Truck', 'cbm' => 28, 'weight' => null,
            'distance' => ['per_km_cents' => 15000, 'tier' => null]],
        ['name' => '10 Wheeler', 'cbm' => 54, 'weight' => null,
            'distance' => ['per_km_cents' => 15000, 'tier' => ['included_metres' => 5000, 'base_cents' => 150000]]],
        ['name' => 'Combined Van', 'cbm' => 60,
            'weight' => ['included_grams' => 15000, 'base_cents' => 150000, 'per_kg_cents' => 4500],
            'distance' => ['per_km_cents' => 15000, 'tier' => ['included_metres' => 15000, 'base_cents' => 12000]]],
    ]);
    $html = view('pricing.freight-document', $data)->render();
    expect($html)->toContain('>Truck size</th>', '<td>17 CBM</td>', '15 kg · <strong>₱1,500.00</strong>',
        '15 km · <strong>₱120.00</strong>', '₱45.00', '₱1,000.00 per worker')
        ->not->toContain('PHP ', 'Extra km only', 'Every km', '<br>');
    $this->get('/api/v1/quotations/trucking-rate-card.pdf?download=1')->assertOk()
        ->assertDownload('cargorush-trucking-rate-card.pdf');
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

it('switches the active route pricing method while preserving the other rates', function (): void {
    $company = $this->makeCompany('Tiered route carrier');
    config(['cargo.quotations.company_code' => $company->code]);
    $manager = User::factory()->create(['role' => Role::Administrator, 'company_id' => $company->id]);
    $path = '/api/v1/pricing/route-quotation';
    $distance = ['included_metres' => 5000, 'base_cents' => 150000];
    $weight = ['included_grams' => 5000, 'base_cents' => 150000, 'per_kg_cents' => 6000];
    $this->actingAs($manager)->putJson($path, ['new_truck_sizes' => [[
        'name' => 'Unpriced truck', 'cbm' => 4, 'quotation_pricing_mode' => 'distance',
    ]]])->assertUnprocessable()->assertJsonValidationErrors('rates');

    $id = $this->actingAs($manager)->putJson($path, ['new_truck_sizes' => [[
        'name' => 'Weight-only Van', 'cbm' => 5, 'quotation_per_km_cents' => null, 'quotation_weight_tier' => $weight,
    ]]])->assertOk()->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight)->json('data.truck_sizes.0.id');
    $this->getJson('/api/v1/quotations/route-options')->assertOk()->assertJsonCount(1, 'data.truck_sizes');
    $this->getJson('/api/v1/pricing/published')->assertOk()->assertJsonPath('data.default_source', 'per-km');

    $this->putJson('/api/v1/quotations/settings', ['rates' => [[
        'id' => $id, 'quotation_per_km_cents' => 10000, 'quotation_distance_tier' => $distance,
    ]]])->assertOk()->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_pricing_mode', 'weight')
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', null);

    $this->putJson($path, ['rates' => [[
        'id' => $id, 'quotation_distance_tier' => ['included_metres' => 5000], 'quotation_weight_tier' => null,
    ]]])->assertUnprocessable()->assertJsonValidationErrors('rates.0.quotation_distance_tier');
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_distance_tier', $distance)
        ->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight);

    $this->putJson($path, ['rates' => [['id' => $id, 'quotation_pricing_mode' => 'distance']]])->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_distance_tier', $distance)
        ->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_pricing_mode', 'distance')
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 10000)
        ->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', null);

    $this->putJson($path, ['rates' => [['id' => $id, 'quotation_pricing_mode' => 'combined', 'quotation_distance_tier' => null]]])
        ->assertUnprocessable()->assertJsonValidationErrors('rates');
    $this->putJson($path, ['rates' => [['id' => $id, 'quotation_pricing_mode' => 'combined']]])->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_distance_tier', $distance);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_pricing_mode', 'combined')
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 10000)
        ->assertJsonPath('data.truck_sizes.0.quotation_distance_tier', $distance)
        ->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight);

    $this->putJson($path, ['rates' => [['id' => $id, 'quotation_pricing_mode' => 'hidden']]])->assertOk();
    $this->getJson('/api/v1/quotations/route-options')->assertOk()->assertJsonCount(0, 'data.truck_sizes');
    $this->putJson($path, ['rates' => [['id' => $id, 'quotation_pricing_mode' => 'weight']]])->assertOk();
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_weight_tier', $weight);
});

it('measures the road route through ordered pins and never produces a straight-line distance', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $path = '/api/v1/pricing/route-quotation/route';
    $stops = [['lat' => 8.50, 'lng' => 124.59], ['lat' => 8.45, 'lng' => 124.63], ['lat' => 8.23, 'lng' => 124.24]];
    $coordinates = [[124.59, 8.5], [124.63, 8.45], [124.24, 8.23]];
    config(['cargo.routing.ors_key' => 'test-key']);
    Http::fake(['api.heigit.org/openrouteservice/*' => Http::response([
        'features' => [[
            'properties' => ['summary' => ['distance' => 105823], 'segments' => [['distance' => 45111.6], ['distance' => 60711.4]]],
            'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
        ]],
    ])]);

    $this->postJson($path, ['stops' => $stops])->assertOk()
        ->assertJsonPath('data.route.metres', 105823)
        ->assertJsonPath('data.route.legs', [45112, 60711])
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
    $new = ['new_truck_sizes' => [
        ['name' => 'Cargo Van', 'cbm' => 3, 'quotation_per_km_cents' => 2550],
        ['name' => 'Box Truck', 'cbm' => 10, 'quotation_per_km_cents' => 4500],
    ]];

    $this->getJson($path)->assertUnauthorized();
    $this->putJson($path, $changes)->assertUnauthorized();

    $this->actingAs($dispatcher)->getJson($path)->assertForbidden();
    $this->putJson($path, $changes)->assertForbidden();
    $this->actingAs($otherManager)->getJson($path)->assertForbidden();
    $this->putJson($path, [...$changes, ...$new])->assertForbidden();

    $this->actingAs($manager)->getJson($path)->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', null);
    $this->putJson($path, $changes)->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 7000);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 7000);

    $this->putJson($path, $new)->assertOk()->assertJsonCount(3, 'data.truck_sizes');
    $this->getJson('/api/v1/pricing/route-quotation')->assertOk()
        ->assertJsonFragment($new['new_truck_sizes'][0]);
    $this->getJson('/api/v1/quotations/route-options')->assertOk()
        ->assertJsonPath('data.truck_sizes.0.quotation_per_km_cents', 2550)
        ->assertJsonPath('data.truck_sizes.1.quotation_per_km_cents', 4500);

    $this->putJson('/api/v1/pricing/route-quotation', ['new_truck_sizes' => [
        ['name' => 'Trailer', 'cbm' => 50, 'quotation_per_km_cents' => 8000],
        ['name' => 'cargo van', 'cbm' => 4, 'quotation_per_km_cents' => 3000],
    ]])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->getJson('/api/v1/quotations/route-options')->assertOk()->assertJsonCount(3, 'data.truck_sizes');
});
