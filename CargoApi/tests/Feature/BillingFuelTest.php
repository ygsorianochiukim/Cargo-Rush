<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Billing\Models\BillingFuelReview;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Trip\Models\Trip;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-25 16:00:00', 'Asia/Manila'));
    app(CompanyProvisioner::class)->provision($this->company);
    $zone = zoneCard(baseCents: 400_000, perKmCents: 0, perKgCents: 0);
    $zone->update(['diesel_baseline_cents' => 4_300]);
    PricingBracket::query()->where('zone_id', $zone->id)->update(['diesel_step_cents' => 1_400]);
    $this->admin = User::factory()->create(['role' => Role::Administrator]);
    $this->customer = Customer::create(['name' => 'Cutoff customer', 'contact' => '09170000000']);
    $assistant = app(AssistantService::class);
    $assistant->update(['enabled' => true, 'discord_billing_channel_id' => '111111111111111111']);
    $assistant->addDiscordUser('222222222222222222', 'Billing');
    $this->botToken = $assistant->issueToken();
    $this->upload = [
        'channel_id' => '111111111111111111', 'discord_user_id' => '222222222222222222',
        'attachment_id' => '333333333333333333', 'filename' => 'diesel.png', 'cutoff' => '2026-11-16',
        'rows' => [
            ['date' => '2026-11-20', 'cdo_cents' => 8600, 'butuan_cents' => 8700],
            ['date' => '2026-11-25', 'cdo_cents' => 8400, 'butuan_cents' => 8700],
        ],
    ];
    $this->trip = fn (string $origin, string $date, array $extra = []) => $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        'origin' => $origin, 'destination' => 'Warehouse', 'customer_id' => $this->customer->id,
        'cargo' => 'Supplies', 'weight_kg' => 100, 'distance_total_m' => 10_000,
        'scheduled_at' => $date.'T07:00:00+08:00', 'status' => 'delivered', ...$extra,
    ])->assertCreated()->json('data.id');
});

it('applies validated image prices to eligible invoices when uploaded from Billing', function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
    app(AssistantService::class)->update(['llm_provider' => 'openai', 'api_key' => 'test-image-key']);
    Http::preventStrayRequests();
    Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
        'choices' => [['message' => ['content' => json_encode(['rows' => $this->upload['rows'], 'unreadable' => false])]]],
    ])]);

    $trip = ($this->trip)('CDO', '2026-11-20');
    $manual = ($this->trip)('CDO', '2026-11-20', ['price_cents' => 500_000]);
    $alreadyBilled = ($this->trip)('CDO', '2026-11-20');
    Invoice::query()->where('trip_id', $alreadyBilled)->update(['billed_at' => now()]);
    $unmatched = ($this->trip)('CDO', '2026-11-21');
    $rate = $this->customer->rates()->create(['label' => 'Negotiated CDO rate', 'amount_cents' => 510_000]);
    $customerPriced = ($this->trip)('CDO', '2026-11-20', ['customer_rate_id' => $rate->id]);
    $rate->update(['amount_cents' => 600_000]);
    $image = fn () => UploadedFile::fake()->image('diesel.png');
    $this->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-12-01', 'image' => $image()])
        ->assertUnprocessable()->assertJsonValidationErrors('rows');
    expect(BillingFuelReview::query()->count())->toBe(0);
    expect(Trip::findOrFail($trip)->price_cents)->toBe(400_000);

    $review = $this->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-20', 'image' => $image()])
        ->assertCreated()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.cutoff_start', '2026-11-16')
        ->assertJsonPath('data.uploaded_by', $this->admin->id)
        ->assertJsonPath('data.approved_by', $this->admin->id)
        ->assertJsonPath('data.rows.0.cdo_cents', 8600)
        ->assertJsonPath('data.changes_count', 1)
        ->json('data.id');
    Http::assertSent(fn ($request) => str_contains($request['messages'][1]['content'][0]['text'], 'JSON')
        && str_starts_with($request['messages'][1]['content'][1]['image_url']['url'], 'data:image/png;base64,'));
    expect(Trip::findOrFail($trip)->price_cents)->toBe(460_200)
        ->and(Invoice::query()->where('trip_id', $trip)->sole()->taxBaseCents())->toBe(460_200)
        ->and(Trip::findOrFail($manual)->price_cents)->toBe(500_000)
        ->and(Trip::findOrFail($customerPriced)->price_cents)->toBe(510_000)
        ->and(Invoice::query()->where('trip_id', $customerPriced)->sole()->taxBaseCents())->toBe(510_000)
        ->and(Trip::findOrFail($alreadyBilled)->price_cents)->toBe(400_000)
        ->and(Trip::findOrFail($unmatched)->price_cents)->toBe(400_000);

    $this->getJson("/api/v1/billing/fuel-reviews/{$review}/changes")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-20', 'image' => $image()])
        ->assertCreated()->assertJsonPath('data.changes_count', 0);
});

it('keeps same-cutoff customer prices, review history and invoice changes separate', function (): void {
    $path = '/api/v1/billing/fuel-reviews';
    $ids = [];
    foreach (['CDI' => 8600, 'Contis' => 7800, 'SafeExpress' => 7400] as $name => $price) {
        $customer = Customer::create(['name' => $name, 'contact' => 'Dispatch']);
        $start = $customer->isSafeexpress() ? '2026-11-18' : '2026-11-16';
        $cutoff = ['cutoff' => $start];
        $ids[$name] = ($this->trip)('CDO', '2026-11-20', ['customer_id' => $customer->id]);
        $rows = [['date' => '2026-11-20', 'cdo_cents' => $price, 'butuan_cents' => $price]];
        $this->postJson($path, [...$cutoff, 'rows' => $rows])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $review = $this->postJson($path, [...$cutoff, 'rows' => $rows, 'customer_id' => $customer->id])
            ->assertCreated()->json('data.id');
        $this->postJson("$path/$review", ['action' => 'approve'])->assertOk()->assertJsonPath('data.changes_count', 1);
        $this->getJson("$path?cutoff=$start&customer_id=$customer->id")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $review);
        $this->postJson("$path/reapply", [...$cutoff, 'customer_id' => $customer->id])->assertOk()->assertJsonPath('data.changes_count', 0);
    }
    foreach (['CDI' => 8600, 'Contis' => 7800, 'SafeExpress' => 7400] as $name => $price) {
        expect(Trip::findOrFail($ids[$name])->diesel_price_cents)->toBe($price);
    }
    $this->getJson("$path?cutoff=2026-11-16")->assertOk()->assertJsonCount(0, 'data');
});

it('accepts manual fuel prices for review without calling image reading', function (): void {
    Http::fake();
    $this->actingAs($this->admin)
        ->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-10-16', 'rows' => $this->upload['rows']])
        ->assertUnprocessable()->assertJsonPath('errors.rows.0',
            'The fuel date 2026-11-20 falls outside the selected cutoff. Select 2026-11-16 to 2026-11-25 or submit one cutoff at a time.');

    $this->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-16', 'rows' => $this->upload['rows']])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.filename', 'Manual fuel prices')
        ->assertJsonPath('data.rows', $this->upload['rows']);
    Http::assertNothingSent();
});

it('lets an administrator replace credentials encrypted with a different application key and retry the image', function (): void {
    $old = new Encrypter(random_bytes(32), 'AES-256-CBC');
    $oldToken = $old->encryptString('old-discord-token');
    DB::table('assistant_settings')->where('company_id', $this->company->id)->update([
        'llm_provider' => 'openai',
        'llm_api_key' => $old->encryptString('old-openai-key'),
        'discord_token' => $oldToken,
    ]);
    Http::preventStrayRequests();
    Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
        'choices' => [['message' => ['content' => json_encode(['rows' => $this->upload['rows'], 'unreadable' => false])]]],
    ])]);

    $trip = ($this->trip)('CDO', '2026-11-20');
    $settings = '/api/v1/assistant/settings';
    $upload = fn () => $this->postJson('/api/v1/billing/fuel-reviews', [
        'customer_id' => $this->customer->id,
        'cutoff' => '2026-11-16', 'image' => UploadedFile::fake()->image('diesel.png'),
    ]);
    $this->getJson($settings)->assertOk()
        ->assertJsonPath('data.has_key', false)
        ->assertJsonPath('data.key_needs_replacement', true)
        ->assertJsonPath('data.discord_token_needs_replacement', true);
    $upload()->assertUnprocessable()->assertJsonValidationErrors('image');
    Http::assertNothingSent();
    expect(BillingFuelReview::query()->count())->toBe(0);

    $this->putJson($settings, ['api_key' => 'replacement-openai-key'])->assertOk()
        ->assertJsonPath('data.has_key', true)
        ->assertJsonPath('data.key_needs_replacement', false)
        ->assertJsonPath('data.discord_token_needs_replacement', true);
    expect(DB::table('assistant_settings')->where('company_id', $this->company->id)->value('discord_token'))->toBe($oldToken);
    $upload()->assertCreated()->assertJsonPath('data.changes_count', 1);
    expect(Trip::findOrFail($trip)->price_cents)->toBe(460_200);
});

it('shows the customer rate band on an invoice without a company pricing zone', function (): void {
    $trip = ($this->trip)('CDO', '2026-11-20');
    $rate = $this->customer->rates()->create(['label' => 'CDI rate', 'amount_cents' => 400_000]);
    $rate->forceFill(['zone_rate' => ['band' => ['code' => 'E1', 'name' => 'Zone E1']]])->save();
    Trip::findOrFail($trip)->forceFill(['pricing_zone_id' => null, 'customer_rate_id' => $rate->id])->save();

    $this->getJson('/api/v1/billing')->assertOk()
        ->assertJsonPath('data.0.trip_zone', ['code' => 'E1', 'name' => 'Zone E1']);
});

it('reads the zone from a booked band label when the rate is unavailable', function (string $label, ?string $code): void {
    $trip = ($this->trip)('CDO', '2026-11-20');
    Trip::findOrFail($trip)->forceFill(['pricing_zone_id' => null, 'customer_rate_id' => null, 'customer_rate_label' => $label])->save();

    $this->getJson('/api/v1/billing')->assertOk()
        ->assertJsonPath('data.0.trip_zone', $code === null ? null : ['code' => $code, 'name' => '']);
})->with([
    ['D · 121 – 160 km · Brand New 28 · Dry Goods', 'D'],
    ['L · 441 km and beyond', 'L'],
    ['Negotiated CDO rate', null],
]);

it('shows the zone and approved diesel on an invoice when the zone rate stays the same', function (): void {
    $zone = PricingZone::query()->sole();
    $zone->update(['diesel_baseline_cents' => 8650]);
    $trip = ($this->trip)('CDO', '2026-11-20');
    $invoice = Invoice::query()->where('trip_id', $trip)->sole();
    $review = $this->postJson('/api/v1/billing/fuel-reviews', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-16', 'rows' => $this->upload['rows']])
        ->assertCreated()->json('data.id');

    $this->postJson("/api/v1/billing/fuel-reviews/{$review}", ['action' => 'approve'])
        ->assertOk()->assertJsonPath('data.changes_count', 0);
    $this->postJson('/api/v1/billing/fuel-reviews/reapply', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-16'])
        ->assertOk()->assertJsonPath('data.changes_count', 0);
    $this->getJson('/api/v1/billing')->assertOk()->assertJsonFragment([
        'id' => $invoice->id,
        'trip_zone' => ['code' => $zone->code, 'name' => $zone->name],
        'trip_diesel_price_cents' => 8600,
        'amount_cents' => $invoice->amount_cents,
    ]);
    expect($invoice->refresh()->taxBaseCents())->toBe(400_000)
        ->and(Trip::findOrFail($trip)->diesel_price_cents)->toBe(8600);
});

it('reapplies the approved daily diesel to a booked CDI zone rate exactly once', function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
    $this->customer->update(['name' => 'CDI']);
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 8000, 'currency' => 'PHP']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code, '--customer' => $this->customer->id])->assertSuccessful();
    $rate = $this->customer->rates()->sole();
    $trip = Trip::findOrFail(($this->trip)('CDO', '2026-11-20', ['customer_rate_id' => $rate->id]));
    $invoice = Invoice::query()->where('trip_id', $trip->id)->sole();
    $original = $invoice->taxBaseCents();
    expect($trip->diesel_price_cents)->toBe(8000);
    BillingFuelReview::create(['cutoff_start' => '2026-11-16', 'discord_user_id' => '', 'filename' => 'diesel.png',
        'status' => 'approved', 'approved_at' => now(), 'attachment_id' => 'approved-cdi',
        'rows' => [['date' => '2026-11-20', 'cdo_cents' => 7400, 'butuan_cents' => 7700]]]);
    $path = '/api/v1/billing/fuel-reviews/reapply';
    $this->postJson($path, ['cutoff' => '2026-11-16'])->assertOk()->assertJsonPath('data.changes_count', 1);
    $this->postJson($path, ['cutoff' => '2026-11-16'])->assertOk()->assertJsonPath('data.changes_count', 0);
    expect($trip->refresh()->diesel_price_cents)->toBe(7400)
        ->and($trip->customer_rate_id)->toBe($rate->id)
        ->and($invoice->refresh()->taxBaseCents())->toBe($original - 6 * 1400);
});

it('applies the zone step as a discount when approved diesel costs less than the baseline', function (): void {
    $zone = PricingZone::query()->sole();
    $zone->update(['diesel_baseline_cents' => 8500]);
    PricingBracket::query()->where('zone_id', $zone->id)->update(['diesel_step_cents' => 1900]);
    $trip = ($this->trip)('CDO', '2026-11-20');
    $invoice = Invoice::query()->where('trip_id', $trip)->sole();
    $review = $this->postJson('/api/v1/billing/fuel-reviews', [
        'customer_id' => $this->customer->id,
        'cutoff' => '2026-11-16',
        'rows' => [['date' => '2026-11-20', 'cdo_cents' => 8200, 'butuan_cents' => 8400]],
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/billing/fuel-reviews/{$review}", ['action' => 'approve'])
        ->assertOk()->assertJsonPath('data.changes_count', 1);
    expect($invoice->refresh()->taxBaseCents())->toBe(394_300)
        ->and(Trip::findOrFail($trip)->fuel_surcharge_cents)->toBe(-5700);
    $this->postJson('/api/v1/billing/fuel-reviews/reapply', ['customer_id' => $this->customer->id, 'cutoff' => '2026-11-16'])
        ->assertOk()->assertJsonPath('data.changes_count', 0);
});

it('reapplies the latest approved CDO diesel price to :dataset and records the change once', function (string $origin): void {
    $trip = ($this->trip)($origin, '2026-11-20');
    $invoice = Invoice::query()->where('trip_id', $trip)->sole();
    $data = [
        'cutoff_start' => '2026-11-16',
        'discord_user_id' => '',
        'filename' => 'diesel.png',
        'status' => 'approved',
    ];
    $old = BillingFuelReview::create([...$data, 'attachment_id' => 'earlier', 'approved_at' => now()->subDay(),
        'rows' => [['date' => '2026-11-20', 'cdo_cents' => 8400, 'butuan_cents' => 8700]]]);
    $latest = BillingFuelReview::create([...$data, 'attachment_id' => 'latest', 'approved_at' => now(),
        'rows' => $this->upload['rows']]);
    $path = '/api/v1/billing/fuel-reviews/reapply';

    $this->postJson($path, ['cutoff' => '2026-11-16'])->assertOk()->assertJsonPath('data.changes_count', 1);
    $this->postJson($path, ['cutoff' => '2026-11-16'])->assertOk()->assertJsonPath('data.changes_count', 0);
    expect($invoice->refresh()->taxBaseCents())->toBe(460_200)
        ->and($invoice->tripBillingStatus())->toBe('pending')
        ->and($old->changes()->count())->toBe(0)
        ->and($latest->changes()->sole()->market)->toBe('cdo');
})->with(['Patag', 'Iso', 'Butuan Depot', 'Unlisted origin']);

it('reviews and audits cutoff-specific pricing and uses the accepted prices when marking later invoices billed', function (): void {
    $cdo = ($this->trip)('Cagayan de Oro City', '2026-11-20');
    $butuan = ($this->trip)('Butuan Depot', '2026-11-25');
    $manual = ($this->trip)('CDO', '2026-11-20', ['price_cents' => 500_000]);
    $otherCutoff = ($this->trip)('Butuan', '2026-11-15');
    $alreadyBilled = ($this->trip)('Butuan', '2026-11-20');
    Invoice::query()->where('trip_id', $alreadyBilled)->update(['billed_at' => now()]);
    $upload = fn (array $input) => $this->withToken($this->botToken)->postJson('/api/v1/assistant/billing-fuel', $input);
    // An authenticated browser session cannot impersonate the Discord bridge.
    $upload($this->upload)->assertForbidden();
    auth()->forgetGuards();
    $this->app['auth']->shouldUse('sanctum');
    $upload([...$this->upload, 'channel_id' => '444444444444444444'])->assertForbidden();
    $id = $upload($this->upload)->assertOk()->assertJsonPath('data.status', 'pending')->json('data.id');
    $upload($this->upload)->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson("/api/v1/billing/fuel-reviews/{$id}", ['action' => 'approve'])->assertForbidden();

    $this->actingAs($this->admin);
    $invoice = fn (string $trip) => Invoice::query()->where('trip_id', $trip)->sole();
    $bill = fn (string $trip) => $this->postJson('/api/v1/billing/trip-status', ['action' => 'billed', 'invoice_ids' => [$invoice($trip)->id]]);
    $bill($cdo)->assertUnprocessable();
    $this->postJson("/api/v1/billing/fuel-reviews/{$id}", ['action' => 'approve'])
        ->assertOk()->assertJsonPath('data.changes_count', 2);
    expect(Trip::findOrFail($cdo)->price_cents)->toBe(460_200)
        ->and(Trip::findOrFail($cdo)->diesel_price_cents)->toBe(8_600)
        ->and(Trip::findOrFail($butuan)->price_cents)->toBe(457_400)
        ->and(Trip::findOrFail($manual)->price_cents)->toBe(500_000)
        ->and(Trip::findOrFail($otherCutoff)->price_cents)->toBe(400_000)
        ->and(Trip::findOrFail($alreadyBilled)->price_cents)->toBe(400_000);
    $this->getJson("/api/v1/billing/fuel-reviews/{$id}/changes")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['market' => 'cdo', 'diesel_cents' => 8600, 'new_trip_price_cents' => 460_200])
        ->assertJsonFragment(['market' => 'cdo', 'diesel_cents' => 8400, 'new_trip_price_cents' => 457_400]);
    $late = ($this->trip)('Butuan Depot', '2026-11-25');
    $this->postJson('/api/v1/billing/trip-status', ['action' => 'billed', 'invoice_ids' => [$invoice($late)->id], 'download_sheet' => true, 'billing_numbers' => [$invoice($late)->id => '000']])
        ->assertOk()->assertDownload('billing-invoice-000.pdf');
    expect(Trip::findOrFail($late)->price_cents)->toBe(457_400)
        ->and($invoice($late)->taxBaseCents())->toBe(457_400)
        ->and($invoice($late)->billed_at)->not->toBeNull();
    $bill($late)->assertNoContent();
    $this->getJson('/api/v1/billing/fuel-reviews?cutoff=2026-11-16')->assertOk()->assertJsonPath('data.0.changes_count', 3);
});

it('registers the new private billing channel only for the server selected in settings', function (): void {
    $assistant = app(AssistantService::class);
    $assistant->update(['discord_billing_channel_id' => null, 'discord_billing_guild_id' => '555555555555555555']);
    $this->withToken($this->botToken)->postJson('/api/v1/assistant/billing-fuel/channel', [
        'channel_id' => '666666666666666666', 'guild_id' => '777777777777777777',
    ])->assertForbidden();
    $this->postJson('/api/v1/assistant/billing-fuel/channel', [
        'channel_id' => '666666666666666666', 'guild_id' => '555555555555555555',
    ])->assertOk()->assertJsonPath('data.channel_id', '666666666666666666');
    $this->getJson('/api/v1/assistant/bot-config')
        ->assertOk()->assertJsonPath('data.discord_billing_channel_id', '666666666666666666');
});

it('serves the three-day reminder and validates the upload date against the cutoff', function (): void {
    $this->withToken($this->botToken)->getJson('/api/v1/assistant/billing-fuel/reminder?channel_id=111111111111111111')
        ->assertOk()->assertJsonPath('data.reminder.start', '2026-11-16')->assertJsonPath('data.reminder.billing_to', '2026-11-28');
    $this->travel(1)->days();
    $this->getJson('/api/v1/assistant/billing-fuel/reminder?channel_id=111111111111111111')
        ->assertOk()->assertJsonPath('data.reminder', null);
    $this->postJson('/api/v1/assistant/billing-fuel', [...$this->upload, 'cutoff' => '2026-12-01'])
        ->assertUnprocessable()->assertJsonValidationErrors(['rows']);
});

it('shows separate approved and pending prices and retains earlier dates after a daily upload', function (): void {
    $older = BillingFuelReview::create([...$this->upload, 'cutoff_start' => '2026-11-16', 'status' => 'approved', 'approved_at' => now()]);
    BillingFuelReview::create([
        ...$this->upload, 'cutoff_start' => '2026-11-16', 'attachment_id' => '444444444444444444',
        'status' => 'approved', 'approved_at' => now(), 'rows' => [['date' => '2026-11-25', 'cdo_cents' => 8800, 'butuan_cents' => 9000]],
    ]);
    $pending = BillingFuelReview::create([
        ...$this->upload, 'cutoff_start' => '2026-11-16', 'attachment_id' => '555555555555555555',
        'rows' => [['date' => '2026-11-20', 'cdo_cents' => 9100, 'butuan_cents' => 9300]],
    ]);
    $overview = '/api/v1/assistant/billing-fuel/overview?channel_id=111111111111111111';
    $this->withToken($this->botToken)->getJson($overview.'&discord_user_id=777777777777777777')->assertForbidden();
    $this->getJson($overview.'&discord_user_id=222222222222222222&latest=1')->assertOk()
        ->assertJsonPath('data.approved_prices.0.cdo_cents', 8800)
        ->assertJsonPath('data.approved_prices.1.cdo_cents', 8600)
        ->assertJsonPath('data.submitted_prices.0.cdo_cents', 9100)
        ->assertJsonPath('data.pending_count', 1);

    $this->actingAs($this->admin)->postJson("/api/v1/billing/fuel-reviews/{$pending->id}", ['action' => 'dismiss'])->assertOk();
    $nextCutoff = BillingFuelReview::create([
        ...$this->upload, 'cutoff_start' => '2026-11-26', 'attachment_id' => '666666666666666666',
        'rows' => [['date' => '2026-11-26', 'cdo_cents' => 9100, 'butuan_cents' => 9300]],
    ]);
    $this->getJson('/api/v1/billing/fuel-reviews?per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 4)->assertJsonPath('data.0.id', $nextCutoff->id);
    $this->getJson('/api/v1/billing/fuel-reviews?cutoff=2026-11-16')->assertOk()
        ->assertJsonCount(3, 'data')->assertJsonPath('data.0.cutoff_start', '2026-11-16');

    $late = ($this->trip)('CDO', '2026-11-20');
    $invoice = Invoice::query()->where('trip_id', $late)->sole();
    $this->postJson('/api/v1/billing/trip-status', ['action' => 'billed', 'invoice_ids' => [$invoice->id]])->assertNoContent();
    expect(Trip::findOrFail($late)->price_cents)->toBe(460_200)
        ->and($older->changes()->count())->toBe(1);
});
