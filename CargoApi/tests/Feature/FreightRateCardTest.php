<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use Illuminate\Support\Facades\View;

it('saves company freight routes, rejects cross-category changes, and keeps other tenants out', function (): void {
    $company = $this->makeCompany('CargoRush Freight');
    $other = $this->makeCompany('Other Freight');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => Role::Administrator]);
    $otherAdmin = User::factory()->create(['company_id' => $other->id, 'role' => Role::Administrator]);
    $dispatcher = User::factory()->create(['company_id' => $company->id, 'role' => Role::Dispatcher]);
    $path = '/api/v1/pricing/freight-cards';
    $input = ['service' => 'sea-lcl-door', 'origin' => 'Cagayan de Oro', 'destination' => 'Cebu',
        'included_milli' => 500, 'base_cents' => 150000, 'excess_cents' => 250000, 'lead_time' => '3 days', 'listed' => true];

    $this->getJson("$path/sea")->assertUnauthorized();
    $this->actingAs($dispatcher)->getJson("$path/sea")->assertForbidden();
    $this->actingAs($admin)->getJson("$path/truck")->assertNotFound();
    $this->postJson("$path/land/rates", $input)->assertJsonValidationErrors('service');
    $this->postJson("$path/sea/rates", [...$input, 'excess_cents' => null])->assertJsonValidationErrors('excess_cents');
    $saved = $this->postJson("$path/sea/rates", $input)->assertOk()->assertJsonPath('data.base_cents', 150000)->json('data');
    $this->postJson("$path/sea/rates", $input)->assertJsonValidationErrors('destination');
    $this->getJson("$path/sea")->assertJsonPath('data.services.0.unit', 'CBM')->assertJsonCount(1, 'data.rates');
    $this->getJson("$path/air")->assertJsonCount(0, 'data.rates');
    $this->putJson("$path/sea/rates/{$saved['id']}", [...$input, 'listed' => false])->assertJsonPath('data.listed', false);

    $this->actingAs($otherAdmin)->getJson("$path/sea")->assertJsonCount(0, 'data.rates');
    $this->putJson("$path/sea/rates/{$saved['id']}", $input)->assertNotFound();
    $this->postJson("$path/sea/rates/{$saved['id']}/quote.pdf", ['quantity_milli' => 1000])->assertNotFound();
});

it('downloads branded rate cards and quotations based on saved prices for each freight mode', function (): void {
    $company = $this->makeCompany('Cargorush Trucking Services');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => Role::Administrator]);
    $this->actingAs($admin);
    $charges = [];
    View::composer('pricing.freight-document', function ($view) use (&$charges): void {
        $charges = $view->getData()['additionalCharges'];
    });
    foreach ([
        'air' => ['air-general', 'PHP 350 per box'],
        'land' => ['land-door', 'PHP 100 per box'],
        'sea' => ['sea-roro-weight', 'PHP 800 per CBM'],
    ] as $mode => [$service, $fee]) {
        $path = "/api/v1/pricing/freight-cards/$mode";
        $input = ['service' => $service, 'origin' => 'Cagayan de Oro', 'destination' => 'Cebu',
            'included_milli' => 5000, 'base_cents' => 150000, 'excess_cents' => 6000, 'lead_time' => null, 'listed' => true];
        $id = $this->postJson("$path/rates", $input)->assertOk()->json('data.id');
        $rateCard = $this->get("$path/rate-card.pdf")->assertOk()->assertDownload("$mode-freight-rate-card.pdf");
        expect(json_encode($charges))->toContain($fee);
        $sheetCharges = $charges;
        $quote = $this->postJson("$path/rates/$id/quote.pdf", ['quantity_milli' => 8250, 'customer' => 'Sample for verification'])
            ->assertOk()->assertDownload("$mode-freight-quotation.pdf");
        expect($charges)->toBe($sheetCharges);
        expect($rateCard->getContent())->toStartWith('%PDF');
        expect($quote->getContent())->toStartWith('%PDF');

        $this->putJson("$path/rates/$id", [...$input, 'included_milli' => null, 'base_cents' => null, 'excess_cents' => null])->assertOk();
        $this->postJson("$path/rates/$id/quote.pdf", ['quantity_milli' => 8250])->assertUnprocessable();
    }
});

it('paginates nationwide routes and filters the entire card by both locations and service', function (): void {
    $company = $this->makeCompany('Nationwide freight');
    $other = $this->makeCompany('Other nationwide freight operator');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => Role::Administrator]);
    $otherAdmin = User::factory()->create(['company_id' => $other->id, 'role' => Role::Administrator]);
    $path = '/api/v1/pricing/freight-cards/sea';
    $rate = ['service' => 'sea-lcl-door', 'origin' => 'Iloilo City, Iloilo', 'destination' => 'Zamboanga City',
        'included_milli' => 500, 'base_cents' => 150000, 'excess_cents' => 250000, 'lead_time' => null, 'listed' => true];
    $this->actingAs($otherAdmin)->postJson("$path/rates", $rate)->assertOk();
    $this->actingAs($admin)->postJson("$path/rates", $rate)->assertOk();
    $this->postJson("$path/rates", [...$rate, 'destination' => 'Davao City, Davao del Sur', 'included_milli' => null,
        'base_cents' => null, 'excess_cents' => null])->assertOk();
    $this->postJson("$path/rates", [...$rate, 'service' => 'sea-lcl-pier'])->assertOk();

    $this->getJson("$path?page=2&per_page=1")->assertOk()->assertJsonCount(1, 'data.rates')
        ->assertJsonPath('data.pagination', ['page' => 2, 'per_page' => 1, 'total' => 3, 'last_page' => 3])
        ->assertJsonPath('data.rates.0.destination', 'Zamboanga City');
    $this->getJson("$path?page=1&per_page=1&origin=iloilo&destination=davao&service=sea-lcl-door")
        ->assertOk()->assertJsonPath('data.pagination.total', 1)
        ->assertJsonPath('data.rates.0.destination', 'Davao City, Davao del Sur')
        ->assertJsonPath('data.rates.0.base_cents', null);
    $this->getJson("$path?service=air-general")->assertJsonValidationErrors('service');
});

it('seeds the published freight lanes and preserves existing company prices when rerun', function (): void {
    $company = $this->makeCompany('Cargo Rush freight seed test');
    $other = $this->makeCompany('Other freight seed test');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => Role::Administrator]);
    $otherAdmin = User::factory()->create(['company_id' => $other->id, 'role' => Role::Administrator]);
    $this->actingAs($admin);
    $path = '/api/v1/pricing/freight-cards';
    $seed = fn (array $options = []) => $this->artisan('cargo:seed-freight-rates', ['--company' => $company->code, ...$options])->assertSuccessful();
    $existing = $this->postJson("$path/air/rates", [
        'service' => 'air-general', 'origin' => 'Manila', 'destination' => 'Bacolod',
        'included_milli' => 5000, 'base_cents' => 125000, 'excess_cents' => 6500, 'lead_time' => null, 'listed' => false,
    ])->assertOk()->json('data');

    $seed(['--dry-run' => true]);
    $this->getJson("$path/air")->assertOk()->assertJsonCount(1, 'data.rates');
    $seed();
    $seed();

    $air = collect($this->getJson("$path/air")->assertOk()->assertJsonCount(76, 'data.rates')->json('data.rates'));
    expect($air->firstWhere('id', $existing['id']))->toBe($existing);
    $butuan = $air->first(fn (array $rate) => $rate['service'] === 'air-general' && $rate['destination'] === 'Butuan');
    expect($butuan['bulk_excess_cents'])->toBe(4500);
    expect($air->contains(fn (array $rate) => $rate['origin'] === 'Butuan' && $rate['destination'] === 'Manila Airport'))->toBeTrue();

    $this->getJson("$path/land")->assertOk()->assertJsonCount(268, 'data.rates')
        ->assertJsonFragment(['destination' => 'San Fernando City, La Union'])
        ->assertJsonFragment(['destination' => 'San Fernando City, Pampanga']);
    $sea = collect($this->getJson("$path/sea")->assertOk()->assertJsonCount(110, 'data.rates')->json('data.rates'));
    expect($sea->where('service', 'sea-lcl-pier')->pluck('origin')->unique()->all())->toBe(['Manila']);

    $quote = [];
    View::composer('pricing.freight-document', function ($view) use (&$quote): void {
        $quote = $view->getData()['quote'];
    });
    $quoteUrl = "$path/air/rates/{$butuan['id']}/quote.pdf";
    $this->postJson($quoteUrl, ['quantity_milli' => 999_000])->assertOk();
    expect($quote['excessUnitCents'])->toBe(6000);
    $this->postJson($quoteUrl, ['quantity_milli' => 1_000_000])->assertOk();
    expect($quote['excessUnitCents'])->toBe(4500);
    expect($quote['excessCents'])->toBe(4_477_500);

    $this->actingAs($otherAdmin)->getJson("$path/air")->assertOk()->assertJsonCount(0, 'data.rates');
});
