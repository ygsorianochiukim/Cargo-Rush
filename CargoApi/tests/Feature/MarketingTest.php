<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Jobs\PublishMarketingDraft;
use App\Domain\Marketing\Jobs\SyncMarketingInsights;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Marketing\Services\MarketingLeadTracking;
use App\Domain\Marketing\Services\PhilippinesTrends;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Tenancy\Support\Tenant;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    app(CompanyProvisioner::class)->provision($this->company);
    $this->admin = User::create([
        'name' => 'Marketing Admin', 'email' => 'marketing@test.test',
        'password' => 'password', 'role' => 'administrator',
    ]);
    $this->admin->forceFill(['portal_access' => ['marketing' => true]])->save();
    $this->actingAs($this->admin);
    $this->brand = [
        'mission' => 'Make hauling easy for local businesses.',
        'vision' => 'Connect businesses across Luzon.',
        'voice' => 'Friendly and practical',
        'audience' => 'Retailers in Luzon',
    ];

    $this->draftContent = [
        'format' => 'reel',
        'hook' => 'Planning your next delivery?',
        'caption' => 'Book a truck for your next shipment.',
        'cta' => 'Ask us for a quote.',
        'visual_brief' => 'Film a truck being loaded.',
    ];
});

it('schedules separate morning and afternoon drafts across five days', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 20:00', 'Asia/Manila'));
    Storage::fake('local');
    config(['services.marketing.facebook_test_company_id' => null]);
    $page = '1234567890';
    $channel = '123456789012345678';
    $reviewer = '222222222222222222';
    MarketingProfile::query()->create([
        'brand' => $this->brand, 'discord_channel_id' => $channel,
        'facebook_test_page_id' => $page, 'facebook_test_page_token' => 'test-page-token',
        'discord_reviewer_id' => $reviewer, 'publish_time' => '09:00',
    ]);
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key', 'discord_token' => 'test-discord']);
    $this->mock(MarketingImages::class, function ($images): void {
        $images->shouldReceive('available')->once()->andReturnTrue();
        $images->shouldReceive('generate')->times(10)->andReturnUsing(function ($company, $plan, MarketingDraft $draft): void {
            $path = "marketing/slot-{$draft->plan_day}.jpg";
            Storage::disk('local')->put($path, 'test image');
            $draft->forceFill(['image_path' => $path])->saveOrFail();
        });
        $images->shouldReceive('ensureCurrentBranding')->times(10);
    });
    $response = fn (string $period): array => ['choices' => [['message' => ['content' => json_encode([
        'drafts' => array_map(fn (int $day): array => [...$this->draftContent, 'topic' => "{$period} {$day}"], range(1, 5)),
    ])]]]];
    $discord = 'https://discord.com/api/v10/channels/'.$channel.'/messages';
    $messages = Http::sequence();
    foreach (range(10, 19) as $slot) {
        if ($slot === 15) {
            $messages->push([], 429, ['Retry-After' => '0.25']);
        }
        $messages->push(['id' => '1234567890123456'.$slot]);
    }
    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel></channel></rss>'),
        PhilippinesTrends::LOGISTICS_RSS => Http::response('<rss><channel></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()->push($response('Morning'))->push($response('Afternoon')),
        $discord => $messages,
    ]);

    $settings = ['page_id' => $page, 'reviewer_id' => $reviewer];
    $this->putJson('/api/v1/marketing/plans/publishing', [...$settings, 'second_publish_time' => '11:00'])
        ->assertUnprocessable()->assertJsonValidationErrors('second_publish_time');
    $this->putJson('/api/v1/marketing/plans/publishing', [...$settings, 'second_publish_time' => '15:00'])
        ->assertOk()->assertJsonPath('data.second_publish_time', '15:00');
    $this->putJson('/api/v1/marketing/plans/publishing', $settings)
        ->assertOk()->assertJsonPath('data.second_publish_time', '15:00');

    $this->postJson('/api/v1/marketing/plans', ['daily_topics' => ['Load safety', null, null, null, null]])
        ->assertAccepted()->assertJsonPath('data.discord_status', 'sent')->assertJsonCount(10, 'data.drafts');
    $drafts = MarketingDraft::query()->orderBy('plan_day')->get();
    expect($drafts->pluck('review_status')->unique()->all())->toBe(['pending'])
        ->and($drafts[0]->topic)->toBe('Load safety')
        ->and($drafts[1]->topic)->toBe('Afternoon 1')
        ->and($drafts[0]->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-05 09:00')
        ->and($drafts[1]->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-05 15:00')
        ->and($drafts[9]->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-09 15:00');
    Http::assertSent(fn (Request $request): bool => $request->url() === $discord
        && str_contains($request->body(), 'Day 5 afternoon') && str_contains($request->body(), "marketing:{$drafts[9]->id}:1:confirm"));
    $this->putJson('/api/v1/marketing/plans/publishing', [...$settings, 'second_publish_time' => null])
        ->assertOk()->assertJsonPath('data.second_publish_time', null);
    expect($drafts[9]->fresh()->publish_at->setTimezone('Asia/Manila')->format('H:i'))->toBe('15:00');
});

it('generates an afternoon draft for each day without Facebook and retries only the unsent Discord group', function (): void {
    Storage::fake('local');
    config(['services.marketing.facebook_test_company_id' => null]);
    $channel = '123456789012345678';
    MarketingProfile::query()->create(['brand' => $this->brand, 'discord_channel_id' => $channel]);
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key', 'discord_token' => 'test-discord']);
    $this->mock(MarketingImages::class, function ($images): void {
        $images->shouldReceive('available')->once()->andReturnTrue();
        $images->shouldReceive('generate')->times(10)->andReturnUsing(function ($company, $plan, MarketingDraft $draft): void {
            $path = "marketing/slot-{$draft->plan_day}.jpg";
            Storage::disk('local')->put($path, 'test image');
            $draft->forceFill(['image_path' => $path])->saveOrFail();
        });
        $images->shouldReceive('ensureCurrentBranding')->times(15);
    });
    $response = fn (string $period): array => ['choices' => [['message' => ['content' => json_encode([
        'drafts' => array_map(fn (int $day): array => [...$this->draftContent, 'topic' => "{$period} {$day}"], range(1, 5)),
    ])]]]];
    $discord = 'https://discord.com/api/v10/channels/'.$channel.'/messages';
    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel></channel></rss>'),
        PhilippinesTrends::LOGISTICS_RSS => Http::response('<rss><channel></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()->push($response('Morning'))->push($response('Afternoon')),
        $discord => Http::sequence()->push(['id' => '123456789012345610'])->push([], 500)->push(['id' => '123456789012345611']),
    ]);

    $planId = $this->postJson('/api/v1/marketing/plans', [
        'include_afternoon' => true,
        'daily_topics' => ['Truck size guide', null, null, null, null],
        'afternoon_topics' => ['Cagayan de Oro delivery quotes', null, null, null, null],
    ])->assertAccepted()
        ->assertJsonPath('data.include_afternoon', true)
        ->assertJsonPath('data.discord_status', 'failed')
        ->assertJsonPath('data.first_publish_at', null)
        ->assertJsonPath('data.second_publish_at', null)
        ->assertJsonCount(10, 'data.drafts')->json('data.id');
    $drafts = MarketingDraft::query()->orderBy('plan_day')->get();
    expect($drafts[0]->topic)->toBe('Truck size guide')
        ->and($drafts[1]->topic)->toBe('Cagayan de Oro delivery quotes')
        ->and($drafts->pluck('publish_at')->unique()->all())->toBe([null])
        ->and($drafts->pluck('review_status')->unique()->all())->toBe([null]);

    $this->postJson('/api/v1/marketing/plans/'.$planId.'/discord')
        ->assertAccepted()->assertJsonPath('data.discord_status', 'sent');
    $messages = Http::recorded(fn (Request $request): bool => $request->url() === $discord)->values();
    expect($messages)->toHaveCount(3)
        ->and($messages[0][0]->body())->toContain('Day 5 morning')
        ->and($messages[2][0]->body())->toContain('Day 5 afternoon');
});

it('creates a branded hiring draft from an active position in the current company', function (): void {
    Storage::fake('local');
    Http::fake();
    $this->company->forceFill(['name' => 'Cargorush Trucking Services'])->saveOrFail();
    $create = fn (string $key, string $status = 'active') => Position::create([
        'key' => $key, 'name' => str($key)->replace('-', ' ')->title()->toString(), 'status' => $status,
    ]);
    $position = $create('delivery-helper');
    $inactive = $create('retired-role', 'inactive');
    $foreign = $this->asCompany($this->makeCompany('Another company'), fn () => $create('foreign-driver'));

    $this->getJson('/api/v1/marketing')->assertOk()
        ->assertJsonPath('data.company_name', 'Cargorush Trucking Services')
        ->assertJsonPath('data.hiring_visuals.driver.label', 'Delivery driver')
        ->assertJsonPath('data.hiring_visuals.warehouse.label', 'Warehouse crew')
        ->assertJsonPath('data.hiring_visuals.office.label', 'Office staff')
        ->assertJsonFragment(['id' => $position->id, 'name' => 'Delivery Helper'])
        ->assertJsonMissing(['id' => $inactive->id])
        ->assertJsonMissing(['id' => $foreign->id]);
    $photo = $this->get('/api/v1/marketing/hiring/photo')->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')->getContent();
    expect(getimagesizefromstring($photo)[2])->toBe(IMAGETYPE_JPEG);
    $driverPhoto = $this->get('/api/v1/marketing/hiring/photo?visual=driver')->assertOk()->getContent();
    $warehousePhoto = $this->get('/api/v1/marketing/hiring/photo?visual=warehouse')->assertOk()->getContent();
    $officePhoto = $this->get('/api/v1/marketing/hiring/photo?visual=office')->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')->getContent();
    expect(array_unique(array_map(fn (string $bytes): string => hash('sha256', $bytes), [
        $photo, $driverPhoto, $warehousePhoto, $officePhoto,
    ])))->toHaveCount(4);
    $this->getJson('/api/v1/marketing/hiring/photo?visual=missing')->assertUnprocessable()->assertJsonValidationErrors('visual');

    $url = '/api/v1/marketing/drafts/hiring';
    $description = 'Assist with loading, unloading, and deliveries.';
    $qualifications = ['Experience loading cargo is an advantage.'];
    $input = [
        'location' => 'Iponan, Cagayan de Oro City',
        'schedule' => 'Monday to Friday, 10 AM to 3 PM',
        'apply' => 'Email your resume to careers@example.com.',
    ];
    foreach ([$inactive, $foreign] as $unavailable) {
        $this->postJson($url, [...$input, 'position_id' => $unavailable->id])
            ->assertUnprocessable()->assertJsonValidationErrors('position_id');
    }
    ob_start();
    imagejpeg(imagecreatetruecolor(1080, 1350));
    $jpeg = ob_get_clean();
    Process::fake(['*' => Process::result(output: $jpeg)]);
    $input['position_id'] = $position->id;
    $this->postJson($url, [...$input, 'pay_amount' => 550])
        ->assertUnprocessable()->assertJsonValidationErrors('pay_basis');
    $this->postJson($url, [...$input, 'allowance_offered' => false, 'allowance_amount' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors('allowance_amount');
    $this->postJson($url, [...$input, 'pay_basis' => 'per_trip', 'allowance_offered' => true])
        ->assertCreated()->assertJsonPath('data.topic', 'Delivery Helper')
        ->assertJsonPath('data.content.hiring.qualifications', [])
        ->assertJsonPath('data.content.hiring.compensation', 'Per-trip pay + Allowance');
    $details = ['job_description' => $description, 'qualifications' => $qualifications];
    $this->patchJson("/api/v1/job-positions/{$foreign->id}", $details)->assertNotFound();
    $this->patchJson("/api/v1/job-positions/{$position->id}", $details)
        ->assertOk()->assertJsonPath('data.qualifications', $qualifications);
    $this->getJson('/api/v1/job-positions')->assertOk()
        ->assertJsonFragment($details)->assertJsonMissing(['id' => $foreign->id]);
    $this->getJson('/api/v1/marketing?kind=hiring')->assertOk()
        ->assertJsonFragment($details);
    $draft = $this->postJson($url, [
        ...$input,
        'job_title' => 'Truck  Helper',
        'urgent' => true,
        'visual' => 'office',
        'pay_basis' => 'per_trip',
        'pay_amount' => 550.50,
        'allowance_offered' => true,
        'allowance_amount' => 100,
        'allowance_basis' => 'daily',
        'benefits' => 'Paid training',
    ])
        ->assertCreated()
        ->assertJsonPath('data.topic', 'Truck Helper')
        ->assertJsonPath('data.content.hook', 'Urgent hiring | Truck Helper')
        ->assertJsonPath('data.content.hiring.position_id', $position->id)
        ->assertJsonPath('data.content.hiring.qualifications', $qualifications)
        ->assertJsonPath('data.content.cta', 'Apply now: '.$input['apply'])
        ->assertJsonPath('data.content.hiring.schedule', $input['schedule'])
        ->assertJsonPath('data.content.hiring.visual', 'office')
        ->assertJsonPath('data.content.hiring.compensation', '₱550.50 a trip + ₱100 allowance a day')
        ->assertJsonPath('data.has_image', true)
        ->json('data');
    expect($draft['content']['caption'])
        ->toContain('₱550.50 a trip + ₱100 allowance a day', 'Additional benefits: Paid training',
            $description, $qualifications[0], 'Based in Iponan, Cagayan de Oro City');
    $image = $this->get('/api/v1/marketing/drafts/'.$draft['id'].'/image')->assertOk()->streamedContent();
    expect(array_slice(getimagesizefromstring($image), 0, 3))->toBe([1080, 1350, IMAGETYPE_JPEG]);
    $this->putJson('/api/v1/marketing/drafts/'.$draft['id'], $this->draftContent)
        ->assertOk()->assertJsonPath('data.content.hiring.urgent', true);
    $marketing = MarketingDraft::create(['topic' => 'Freight', 'content' => $this->draftContent]);
    $this->getJson('/api/v1/marketing?kind=hiring')->assertOk()
        ->assertJsonCount(2, 'data.drafts')
        ->assertJsonMissing(['id' => $marketing->id]);
    $this->getJson('/api/v1/marketing?kind=marketing')->assertOk()
        ->assertJsonCount(1, 'data.drafts')
        ->assertJsonPath('data.drafts.0.id', $marketing->id);

    $position->update(['name' => 'Fleet Helper']);
    $this->getJson("/api/v1/marketing/hiring/positions/{$position->id}/last-listing")->assertOk()
        ->assertJsonPath('data.listing.job_title', 'Truck Helper')
        ->assertJsonPath('data.listing.visual', 'office')
        ->assertJsonPath('data.listing.pay_amount', 550.5)
        ->assertJsonPath('data.listing.allowance_basis', 'daily');
    foreach ([$inactive, $foreign] as $unavailable) {
        $this->getJson("/api/v1/marketing/hiring/positions/{$unavailable->id}/last-listing")->assertNotFound();
    }

    $legacy = $create('warehouse-assistant');
    $legacyUrl = "/api/v1/marketing/hiring/positions/{$legacy->id}/last-listing";
    $this->getJson($legacyUrl)->assertOk()->assertJsonPath('data.listing', null);
    MarketingDraft::create([
        'topic' => $legacy->name,
        'content' => [...$this->draftContent, 'hiring' => [
            'qualifications' => ['Can prepare outgoing loads.'],
            'compensation' => '₱1,200.50 a trip + Allowance a day',
        ]],
    ]);
    $this->getJson($legacyUrl)->assertOk()
        ->assertJsonPath('data.listing.pay_basis', 'per_trip')
        ->assertJsonPath('data.listing.pay_amount', 1200.5)
        ->assertJsonPath('data.listing.allowance_offered', true)
        ->assertJsonPath('data.listing.allowance_basis', 'daily');

    $office = Position::query()->where('key', 'office-staff')->firstOrFail();
    $office->update(['job_description' => 'Coordinate customer inquiries.', 'qualifications' => ['Experience with spreadsheets.']]);
    $combined = Arr::except($input, ['position_id']);
    $this->postJson($url, [...$combined, 'position_ids' => [$position->id, $foreign->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('position_ids');
    $this->postJson($url, [...$combined, 'position_ids' => [$position->id, $position->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('position_ids.1');
    $combinedDraft = $this->postJson($url, [...$combined, 'position_ids' => [$position->id, $office->id]])
        ->assertCreated()
        ->assertJsonPath('data.topic', 'Fleet Helper • Office Staff')
        ->assertJsonPath('data.content.hiring.positions.0.id', $position->id)
        ->assertJsonPath('data.content.hiring.positions.1.id', $office->id)
        ->json('data');
    expect($combinedDraft['content']['caption'])->toContain(
        "Fleet Helper\n{$description}", $qualifications[0],
        "Office Staff\nCoordinate customer inquiries.", 'Experience with spreadsheets.',
    );
    Http::assertNothingSent();
});

it('archives and restores hiring drafts without changing their publishing status', function (): void {
    Http::fake();
    $draft = MarketingDraft::create([
        'topic' => 'Truck Helper',
        'content' => [...$this->draftContent, 'hiring' => ['position_id' => 'helper']],
    ]);
    $published = MarketingDraft::create([
        'topic' => 'Published hiring', 'review_status' => 'published',
        'content' => [...$this->draftContent, 'hiring' => ['position_id' => 'helper']],
    ]);
    $published->forceFill(['facebook_post_id' => '123456_987'])->saveOrFail();
    $publishing = MarketingDraft::create([
        'topic' => 'Publishing hiring', 'review_status' => 'publishing',
        'content' => [...$this->draftContent, 'hiring' => ['position_id' => 'helper']],
    ]);
    $marketing = MarketingDraft::create(['topic' => 'Other post', 'content' => $this->draftContent]);
    $base = '/api/v1/marketing';
    $archive = fn (MarketingDraft $item, bool $archived = true) => $this->putJson(
        $base."/drafts/{$item->id}/hiring-archive", ['archived' => $archived],
    );

    $archive($publishing)->assertConflict();
    $archive($marketing)->assertNotFound();
    $archivedAt = $archive($draft)->assertOk()->json('data.archived_at');
    expect($archivedAt)->not->toBeNull();
    $archive($draft)->assertOk()->assertJsonPath('data.archived_at', $archivedAt);
    $archive($published)->assertOk()->assertJsonPath('data.review_status', 'published');

    $this->getJson($base.'?kind=hiring')->assertOk()->assertJsonPath('data.drafts.0.id', $publishing->id);
    $this->getJson($base.'/hiring/archive')->assertOk()->assertJsonCount(2, 'data');
    $this->postJson($base."/drafts/{$draft->id}/publish-hiring", ['page_id' => '123456'])->assertConflict();
    $this->putJson($base."/drafts/{$draft->id}", $this->draftContent)->assertConflict();

    $archive($draft, false)->assertOk()->assertJsonPath('data.archived_at', null);
    $archive($published, false)->assertOk()->assertJsonPath('data.facebook_post_id', '123456_987');
    $this->getJson($base.'/hiring/archive')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($base.'?kind=hiring')->assertOk()->assertJsonCount(3, 'data.drafts');
    Http::assertNothingSent();
});

it('publishes a saved hiring draft to the confirmed Facebook Page only once', function (): void {
    Storage::fake('local');
    $page = '123456789012345';
    config([
        'services.marketing.facebook_test_company_id' => $this->company->id,
        'services.marketing.facebook_test_page_id' => $page,
        'services.marketing.facebook_test_page_token' => 'hiring-test-token',
        'services.marketing.discord_reviewer_id' => null,
    ]);
    $draft = MarketingDraft::create([
        'topic' => 'Truck Helper',
        'content' => [
            ...$this->draftContent,
            'hook' => "We're hiring Truck Helpers",
            'caption' => 'Assist with loading and deliveries.',
            'cta' => 'Message this page to apply.',
            'hiring' => ['position_id' => 'helper'],
        ],
    ]);
    $url = "/api/v1/marketing/drafts/{$draft->id}/publish-hiring";
    Http::preventStrayRequests();
    Http::fake([
        'https://graph.facebook.com/v27.0/me*' => Http::response(['id' => $page]),
        "https://graph.facebook.com/v27.0/{$page}/photos" => Http::response(['post_id' => "{$page}_4567"]),
    ]);
    $this->getJson('/api/v1/marketing?kind=hiring')->assertOk()->assertJsonPath('data.hiring_facebook_page', $page);
    $this->postJson($url, ['page_id' => '987654321987654'])->assertConflict();
    $this->postJson($url, ['page_id' => $page])->assertUnprocessable();
    Http::assertNothingSent();

    ob_start();
    imagejpeg(imagecreatetruecolor(5, 5));
    Storage::disk('local')->put('marketing/hiring.jpg', ob_get_clean());
    $draft->forceFill(['image_path' => 'marketing/hiring.jpg'])->saveOrFail();
    $this->postJson($url, ['page_id' => $page])->assertOk()
        ->assertJsonPath('data.review_status', 'published')
        ->assertJsonPath('data.facebook_post_id', "{$page}_4567");
    $this->postJson($url, ['page_id' => $page])->assertConflict();
    $this->putJson("/api/v1/marketing/drafts/{$draft->id}", $this->draftContent)->assertConflict();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->body(), 'Assist with loading and deliveries.')
        && str_contains($request->body(), 'Message this page to apply.')
        && ! str_contains($request->body(), 'Request a quote'));
    Http::assertSentCount(2);
});

it('searches Google Places on demand without storing the results', function (): void {
    $this->company->forceFill(['name' => 'Cargo Rush'])->saveOrFail();
    config([
        'services.marketing.outreach_company_id' => $this->company->id,
        'services.marketing.brave_search_key' => null,
        'services.marketing.google_places_key' => null,
    ]);
    $path = '/api/v1/marketing/prospects';
    $criteria = ['sector' => 'Wholesale distributors', 'region' => 'Northern Mindanao'];
    $query = [...$criteria, 'provider' => 'google'];
    $url = 'https://places.googleapis.com/v1/places:searchText';
    Http::preventStrayRequests();
    Http::fake([$url => Http::sequence()->push(['places' => [[
        'id' => 'test-place',
        'displayName' => ['text' => 'Directory listing'],
        'formattedAddress' => 'Cagayan de Oro, Philippines',
        'googleMapsUri' => 'https://maps.google.com/?cid=123',
        'websiteUri' => 'https://example.com/',
        'attributions' => [['provider' => 'Test provider', 'providerUri' => 'https://example.org/']],
    ], [
        'id' => 'test-place-2',
        'displayName' => ['text' => 'Listing without a website'],
    ]]])->pushStatus(403)]);

    $this->postJson($path.'/search', $query)->assertServiceUnavailable();
    Http::assertNothingSent();
    config(['services.marketing.google_places_key' => 'test-places-key']);
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.search_providers', ['brave' => false, 'google' => true, 'directory' => true]);
    $this->postJson($path.'/search', [...$criteria, 'provider' => 'other'])->assertUnprocessable();
    $this->postJson($path.'/search', $query)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Directory listing')
        ->assertJsonPath('data.0.address', 'Cagayan de Oro, Philippines')
        ->assertJsonPath('data.0.maps_url', 'https://maps.google.com/?cid=123')
        ->assertJsonPath('data.0.website_url', 'https://example.com/')
        ->assertJsonPath('data.0.attributions.0.name', 'Test provider')
        ->assertJsonPath('data.1.website_url', null)
        ->assertDontSee('test-places-key');
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'POST'
        && $request->hasHeader('X-Goog-Api-Key', 'test-places-key')
        && $request->hasHeader('X-Goog-FieldMask')
        && $request['textQuery'] === 'Wholesale distributors in Northern Mindanao, Philippines'
        && $request['regionCode'] === 'PH');
    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.prospects');
    $this->postJson($path, [
        ...$criteria,
        'source_url' => 'https://example.com/contact',
        'name' => 'Verified business name',
        'email' => 'sales@example.com',
    ])->assertCreated()->assertJsonPath('data.name', 'Verified business name');
    $this->postJson($path.'/search', $query)->assertStatus(502)->assertDontSee('test-places-key');
    config(['services.marketing.outreach_company_id' => null]);
    $this->postJson($path.'/search', $query)->assertForbidden();
    Http::assertSentCount(2);
});

it('researches public business inboxes and only sends one reviewed message per prospect', function (): void {
    $this->company->forceFill(['name' => 'Cargo Rush'])->saveOrFail();
    config([
        'services.marketing.outreach_company_id' => $this->company->id,
        'services.marketing.brave_search_key' => 'test-search-key',
        'services.marketing.outreach_mailer' => 'smtp',
    ]);
    Http::preventStrayRequests();
    Http::fake(['https://api.search.brave.com/res/v1/web/search*' => Http::response(['web' => ['results' => [
        ['url' => 'https://www.acme-example.com/contact', 'title' => '<strong>Acme Distribution</strong>',
            'description' => 'Reach jane@acme-example.com or sales@acme-example.com.'],
        ['url' => 'https://www.acme-example.com/about', 'title' => 'Acme home'],
        ['url' => 'https://www.linkedin.com/company/acme', 'title' => 'Acme on LinkedIn'],
        ['url' => 'https://others.example.com/', 'title' => 'Other distributor', 'description' => 'Email outside@example.net'],
    ]]])]);
    $path = '/api/v1/marketing/prospects';
    $criteria = ['sector' => 'Distribution', 'region' => 'Mindanao'];
    $search = $this->postJson($path.'/search', $criteria)->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.email', 'sales@acme-example.com')
        ->assertJsonPath('data.1.email', null)->assertDontSee('test-search-key')->json('data.0');
    Http::assertSent(fn (Request $request) => $request->hasHeader('X-Subscription-Token', 'test-search-key'));
    $candidate = [...$criteria, 'source_url' => $search['source_url'], 'name' => $search['name'], 'email' => $search['email']];
    $this->postJson($path, [...$candidate, 'email' => 'jane@acme-example.com'])->assertUnprocessable();
    $row = $this->postJson($path, $candidate)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
    $this->postJson($path, $candidate)->assertOk()->assertJsonPath('data.id', $row['id']);
    $prospectPath = $path.'/'.$row['id'];
    $draft = ['email' => 'sales@acme-example.com', 'subject' => 'A Mindanao freight quote', 'body' => 'Hello, can we quote your next shipment?'];
    $this->patchJson($prospectPath, $draft)->assertOk()->assertJsonPath('data.subject', $draft['subject']);
    $this->postJson($prospectPath.'/send', $draft)->assertUnprocessable();
    $mailer = Mockery::mock(Mailer::class);
    Mail::shouldReceive('mailer')->once()->with('smtp')->andReturn($mailer);
    $mailer->shouldReceive('raw')->once()->withArgs(function (string $body, Closure $callback) use ($draft): bool {
        $email = new Email;
        $callback(new Message($email));

        return str_contains($body, $draft['body'])
            && str_contains($body, 'unsubscribe')
            && str_contains($body, 'https://www.cargorush-logistics.com/')
            && $email->getTo()[0]->getAddress() === $draft['email']
            && $email->getReplyTo()[0]->getAddress() === 'cargorush.ssrvices@gmail.com'
            && $email->getSubject() === $draft['subject'];
    })->andReturn(Mockery::mock(SentMessage::class));
    $approved = [...$draft, 'approved' => true];
    $this->postJson($prospectPath.'/send', $approved)->assertOk()->assertJsonPath('data.status', 'sent');
    $this->postJson($prospectPath.'/send', $approved)->assertConflict();
    $this->postJson($prospectPath.'/suppress')->assertOk()->assertJsonPath('data.status', 'suppressed');
    $this->getJson($path)->assertOk()->assertJsonPath('data.prospects.0.status', 'suppressed');
    config(['services.marketing.outreach_company_id' => 'another-company']);
    $this->getJson($path)->assertOk()->assertJsonPath('data.enabled', false)->assertJsonCount(0, 'data.prospects');
    $this->postJson($path.'/search', $criteria)->assertForbidden();
});

it('looks up free listings and annotates saved outreach by company domain', function (): void {
    $this->company->forceFill(['name' => 'Cargo Rush'])->saveOrFail();
    config(['services.marketing.outreach_company_id' => $this->company->id]);
    $path = '/api/v1/marketing/prospects';
    $criteria = ['sector' => 'Wholesale distributors', 'region' => 'Northern Mindanao'];
    $saved = $this->postJson($path, [
        ...$criteria, 'source_url' => 'https://www.example.com/contact',
        'name' => 'Saved wholesale', 'email' => 'sales@example.com',
    ])->assertCreated()->json('data');
    Http::preventStrayRequests();
    Http::fake([
        'https://nominatim.openstreetmap.org/search*' => Http::response([
            ['category' => 'boundary', 'boundingbox' => ['7.3', '9.6', '123.5', '125.9']],
        ]),
        'https://overpass.private.coffee/api/interpreter' => Http::sequence()->push(['elements' => [
            ['type' => 'node', 'id' => 36, 'tags' => [
                'name' => 'Example Wholesale', 'contact:website' => 'https://example.com/',
                'contact:email' => 'person@example.com; sales@example.com', 'contact:phone' => '+63 88 555 0101',
                'addr:city' => 'Cagayan de Oro',
            ]],
            ['type' => 'way', 'id' => 37, 'tags' => ['name' => 'Wholesale warehouse']],
        ]])->pushStatus(502),
        'https://photon.komoot.io/api/*' => Http::response(['features' => [
            ['properties' => [
                'name' => 'Fallback store', 'osm_type' => 'N', 'osm_id' => 38,
                'osm_key' => 'shop', 'countrycode' => 'PH', 'city' => 'Cagayan de Oro',
            ]],
        ]]),
    ]);
    $search = [...$criteria, 'provider' => 'directory'];
    $this->postJson($path.'/search', $search)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.email', 'sales@example.com')
        ->assertJsonPath('data.0.phone', '+63 88 555 0101')
        ->assertJsonPath('data.0.address', 'Cagayan de Oro')
        ->assertJsonPath('data.0.outreach.id', $saved['id'])
        ->assertJsonPath('data.0.outreach.status', 'draft')
        ->assertJsonPath('data.1.listing_url', 'https://www.openstreetmap.org/way/37')
        ->assertJsonPath('data.1.source_url', null);
    $this->postJson($path.'/search', $search)->assertOk();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://overpass.private.coffee/api/interpreter'
        && str_contains($request['data'], '["shop"="wholesale"]')
        && str_contains($request['data'], '(7.300000,123.500000,9.600000,125.900000)'));
    Http::assertSentCount(2);
    $this->postJson($path.'/search', [...$search, 'sector' => 'Factories'])->assertOk()
        ->assertJsonPath('data.0.name', 'Fallback store')
        ->assertJsonPath('data.0.address', 'Cagayan de Oro')
        ->assertJsonPath('data.0.source_url', null);
    Http::assertSentCount(4);
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.prospects');
});

it('records matching Gmail outreach and blocks a second send', function (): void {
    $this->company->forceFill(['name' => 'Cargo Rush'])->saveOrFail();
    config([
        'services.marketing.outreach_company_id' => $this->company->id,
        'services.marketing.outreach_mailer' => 'smtp',
        'services.marketing.gmail_sent_client_id' => 'client',
        'services.marketing.gmail_sent_client_secret' => 'secret',
        'services.marketing.gmail_sent_refresh_token' => 'refresh',
    ]);
    $path = '/api/v1/marketing/prospects';
    $draft = $this->postJson($path, [
        'sector' => 'Wholesale', 'region' => 'Mindanao', 'source_url' => 'https://example.com/contact',
        'name' => 'Example Wholesale', 'email' => 'sales@example.com',
    ])->assertCreated()->json('data');
    $prospect = $path.'/'.$draft['id'];
    $date = now()->subDay()->startOfSecond();
    $gmail = 'https://gmail.googleapis.com/gmail/v1/users/me';
    Http::preventStrayRequests();
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'temporary-token']),
        $gmail.'/profile*' => Http::response(['emailAddress' => 'cargorush.ssrvices@gmail.com']),
        $gmail.'/messages?*' => Http::sequence()->push(['messages' => [['id' => '123']]])->push(['messages' => [['id' => '456']]]),
        $gmail.'/messages/123*' => Http::response([
            'internalDate' => (string) $date->getTimestampMs(),
            'payload' => ['headers' => [['name' => 'To', 'value' => 'Other <presales@example.com>']]],
        ]),
        $gmail.'/messages/456*' => Http::response([
            'internalDate' => (string) $date->getTimestampMs(),
            'payload' => ['headers' => [['name' => 'To', 'value' => 'Sales <SALES@example.com>']]],
        ]),
    ]);
    Mail::shouldReceive('mailer')->never();
    $this->postJson($prospect.'/check-sent')->assertOk()->assertJsonPath('data.found', false)
        ->assertJsonPath('data.prospect.status', 'draft');
    $this->postJson($prospect.'/send', [
        'approved' => true, 'email' => 'sales@example.com', 'subject' => 'A freight quote', 'body' => 'Can we quote a shipment?',
    ])->assertConflict();
    $this->postJson($prospect.'/check-sent')->assertOk()->assertJsonPath('data.found', true)
        ->assertJsonPath('data.prospect.status', 'sent')
        ->assertJsonPath('data.prospect.sent_at', $date->toISOString());
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $gmail.'/messages?')
        && str_contains($request->url(), 'labelIds=SENT') && str_contains($request->url(), 'q=to%3Asales%40example.com'));
    Http::assertSentCount(8);
});

it('reports website activity and the lead pipeline by Philippine day', function (): void {
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 5)->setTime(0, 15));
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'website-test-token',
    ]);
    $headers = ['Authorization' => 'Bearer website-test-token'];
    $activity = '/api/v1/marketing/webhooks/website-activity';
    $view = ['path' => '/quote', 'event' => 'view'];
    $this->postJson($activity, $view)->assertForbidden();
    $this->postJson($activity, ['path' => '/quote?email=test', 'event' => 'view'], $headers)->assertUnprocessable();
    $this->postJson($activity, $view, $headers)->assertNoContent();
    $this->postJson($activity, $view, $headers)->assertNoContent();
    $this->postJson($activity, ['path' => '/', 'event' => 'quote_click'], $headers)->assertNoContent();

    $draft = app(Tenant::class)->use($this->company, function (): MarketingDraft {
        $plan = MarketingPlan::query()->create([
            'brand' => $this->brand, 'status' => 'ready', 'discord_channel_id' => '123456789012345678',
        ]);
        $draft = $plan->drafts()->create(['topic' => 'Holiday deliveries', 'content' => $this->draftContent,
            'plan_day' => 1, 'review_status' => 'published']);
        $draft->forceFill(['facebook_post_id' => '12345_67890'])->saveOrFail();
        $oldLead = MarketingLead::query()->create(['channel' => 'manual', 'event_key' => hash('sha256', 'old-lead')]);
        $oldLead->forceFill(['created_at' => now()->subDays(10)])->save();

        return $draft;
    });
    $submission = [
        'quote_reference' => 'QUOTE-analytics-test',
        'website_form' => 'quote',
        'contact_name' => 'Ana Test',
        'email' => 'ana@example.test',
        'phone' => '09170000000',
        'notes' => 'Service: Freight',
        'utm_content' => $draft->id,
    ];
    $path = '/api/v1/marketing/webhooks/quote';
    $lead = $this->postJson($path, $submission, $headers)->assertOk()->assertJsonPath('data.attributed', true)->json('data.id');
    $this->postJson($path, $submission, $headers)->assertOk()->assertJsonPath('data.id', $lead);
    $this->postJson($path, ['quote_reference' => 'CONTACT-analytics-test', 'website_form' => 'contact'], $headers)->assertOk();
    $this->patchJson('/api/v1/marketing/leads/'.$lead, ['status' => 'qualified'])->assertOk();

    $this->getJson('/api/v1/marketing/analytics?days=8')->assertUnprocessable();
    $this->getJson('/api/v1/marketing/analytics?days=7')->assertOk()
        ->assertJsonPath('data.lead_total', 2)->assertJsonPath('data.unattributed', 1)
        ->assertJsonPath('data.previous_lead_total', 1)
        ->assertJsonPath('data.stages.2', ['key' => 'qualified', 'total' => 1])
        ->assertJsonPath('data.website.forms', ['quote' => 1, 'contact' => 1, 'unspecified' => 0])
        ->assertJsonPath('data.website.pages.0', ['path' => '/quote', 'views' => 2])
        ->assertJsonPath('data.website.clicks.0', ['key' => 'quote_click', 'total' => 1])
        ->assertJsonPath('data.daily.6', ['date' => '2026-12-05', 'leads' => 2, 'views' => 2])
        ->assertJsonPath('data.top_posts.0.leads', 1)
        ->assertDontSee('ana@example.test');
    $this->getJson('/api/v1/marketing/leads?days=7&status=qualified')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.contact_name', 'Ana Test')
        ->assertJsonPath('data.0.website_form', 'quote');
});

it('uses the saved brand and a current trend to generate editable drafts without exposing the key', function (): void {
    $this->company->forceFill(['name' => 'Cargorush Logistics, Inc.'])->saveOrFail();
    $key = 'sk-test-marketing-key';
    $this->putJson('/api/v1/assistant/settings', ['llm_provider' => 'openai', 'api_key' => $key])->assertOk();
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();

    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel><item><title>Retail deliveries</title></item></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['drafts' => [
                [...$this->draftContent, 'caption' => 'Book your next shipment with Cargorush Logistics, Inc. today.', 'trend_index' => 0],
                [...$this->draftContent, 'hook' => 'Shipping this weekend?', 'trend_index' => null],
            ]], JSON_THROW_ON_ERROR)]]],
        ]),
    ]);

    $created = $this->postJson('/api/v1/marketing/drafts', [
        'topic' => 'Weekend hauling', 'use_trends' => true,
    ])->assertCreated()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.content.caption', 'Book your next shipment with Cargorush Logistics Trucking Services today.')
        ->assertJsonPath('data.0.trend.topic', 'Retail deliveries')
        ->assertJsonPath('data.1.trend', null)
        ->assertJsonMissingPath('data.0.company_id');

    Http::assertSent(function (Request $request) use ($key): bool {
        if ($request->url() !== 'https://api.openai.com/v1/chat/completions') {
            return false;
        }

        $brief = json_decode($request['messages'][1]['content'], true);

        return $request->hasHeader('Authorization', 'Bearer '.$key)
            && $brief['brand']['company'] === 'Cargorush Logistics Trucking Services'
            && $brief['brand']['mission'] === $this->brand['mission']
            && $brief['official_brand_guide']['company'] === 'Cargorush Logistics Trucking Services'
            && $brief['official_brand_guide']['tagline'] === 'Speed You Can Trust'
            && str_contains($brief['official_brand_guide']['visuals'], 'Truck')
            && $brief['post_topic'] === 'Weekend hauling'
            && $brief['philippines_search_topics'] === ['Retail deliveries'];
    });

    $id = $created->json('data.0.id');
    $this->putJson('/api/v1/marketing/drafts/'.$id, [...$this->draftContent, 'hook' => 'Ready to ship?'])
        ->assertOk()
        ->assertJsonPath('data.content.hook', 'Ready to ship?');

    $dashboard = $this->getJson('/api/v1/marketing')->assertOk()
        ->assertJsonPath('data.ai_configured', true)
        ->assertJsonPath('data.brand.mission', $this->brand['mission'])
        ->assertJsonPath('data.brand_guide.vision', 'Be the logistics partner Mindanao businesses turn to first for dependable, accountable cargo transport.')
        ->assertJsonCount(2, 'data.drafts');
    expect($dashboard->getContent())->not->toContain($key);
    $this->get('/api/v1/marketing/brand/truck-logo')->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('corrects the former company name in saved unpublished Cargorush captions', function (): void {
    $this->company->forceFill(['name' => 'Cargorush Logistics, Inc.'])->saveOrFail();
    $caption = 'Ship with Cargorush Logistics, Inc. this weekend.';
    $attributes = ['topic' => 'Weekend hauling', 'content' => [...$this->draftContent, 'caption' => $caption]];
    $draft = MarketingDraft::query()->create($attributes);
    $published = MarketingDraft::query()->create([...$attributes, 'review_status' => 'published']);
    $other = $this->makeCompany('Other Haulage');
    $otherDraft = $this->asCompany($other, fn () => MarketingDraft::query()->create($attributes));

    $migration = require database_path('migrations/2026_12_11_000100_correct_cargorush_marketing_captions.php');
    $migration->up();
    $migration->up();

    expect($draft->refresh()->content)->toBe([
        ...$this->draftContent, 'caption' => 'Ship with Cargorush Logistics Trucking Services this weekend.',
    ]);
    expect($published->refresh()->content['caption'])->toBe($caption);
    expect($this->asCompany($other, fn () => $otherDraft->refresh()->content['caption']))->toBe($caption);
});

it('scopes brand and drafts to the signed-in company', function (): void {
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $draft = MarketingDraft::query()->create([
        'topic' => 'Private launch', 'content' => $this->draftContent,
    ]);
    $other = $this->makeCompany('Other Haulage');
    app(CompanyProvisioner::class)->provision($other);
    $otherAdmin = $this->asCompany($other, fn () => User::create([
        'name' => 'Other Admin', 'email' => 'other-marketing@test.test',
        'password' => 'password', 'role' => 'owner',
    ]));

    $this->actingAs($otherAdmin)->getJson('/api/v1/marketing')->assertOk()
        ->assertJsonPath('data.brand', null)
        ->assertJsonCount(0, 'data.drafts');
    $this->putJson('/api/v1/marketing/drafts/'.$draft->id, $this->draftContent)->assertNotFound();
});

it('reports missing AI configuration before making external requests', function (): void {
    Http::preventStrayRequests();
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $this->postJson('/api/v1/marketing/drafts', ['topic' => 'Test offer'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('generation');
    Http::assertNothingSent();
});

it('checks the saved Discord token and channel without posting a message', function (): void {
    $channel = '123456789012345678';
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $this->putJson('/api/v1/marketing/plans/channel', ['channel_id' => $channel])->assertOk();
    AssistantSetting::query()->create(['discord_token' => 'test-bot-token']);

    $url = 'https://discord.com/api/v10/channels/'.$channel;
    Http::preventStrayRequests();
    Http::fake([$url => Http::sequence()
        ->pushStatus(401)->push(['code' => 50001], 403)->push(['type' => 2])->push(['type' => 0])]);

    $check = '/api/v1/marketing/plans/discord-check';
    $this->getJson($check)->assertStatus(502)->assertJsonPath('message', 'Discord rejected the bot token. Update it in Marketing Publishing settings, then retry delivery.');
    $this->getJson($check)->assertStatus(502)->assertJsonPath('message', 'The bot cannot access this Discord channel. Grant it View Channel and retry.');
    $this->getJson($check)->assertUnprocessable();
    $this->getJson($check)->assertOk()->assertJsonPath('data.accessible', true);
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === $url
        && $request->hasHeader('Authorization', 'Bot test-bot-token'));
});

it('generates five illustrated posts, sends the Discord review, and approves only two or three posts', function (): void {
    config(['app.marketing_url' => 'https://marketing.example.test']);
    Storage::fake('local');
    $channel = '123456789012345678';
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'sk-test-marketing', 'discord_token' => 'test-bot-token']);
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $this->putJson('/api/v1/marketing/plans/channel', ['channel_id' => $channel])->assertOk();

    $ideas = array_map(fn (int $day): array => [
        ...$this->draftContent, 'format' => 'photo', 'topic' => 'Idea '.$day, 'trend_index' => $day === 1 ? 0 : null,
    ], range(1, 5));
    $discordUrl = 'https://discord.com/api/v10/channels/'.$channel.'/messages';
    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel><item><title>Retail deliveries</title></item></channel></rss>'),
        PhilippinesTrends::LOGISTICS_RSS => Http::response('<rss><channel><item><title>Freight planning</title><source>Local publisher</source><link>https://news.google.com/rss/articles/test</link><pubDate>'.now()->subDay()->toRfc2822String().'</pubDate></item></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['drafts' => $ideas], JSON_THROW_ON_ERROR)]]],
        ]),
        $discordUrl => Http::sequence()->pushStatus(401)->push(['id' => '123456789012345679']),
    ]);

    $process = clone Process::getFacadeRoot();
    Process::fake(['*' => Process::result(exitCode: 1)]);
    $topics = ['Freight planning', 'Loading safely', 'Warehouse pickups', 'Rural routes', 'Delivery windows'];
    $this->postJson('/api/v1/marketing/plans', ['daily_topics' => ['Day one']])
        ->assertUnprocessable()->assertJsonValidationErrors('daily_topics');
    $this->postJson('/api/v1/marketing/plans', ['daily_topics' => ['Freight', 'freight', null, null, null]])
        ->assertUnprocessable()->assertJsonValidationErrors(['daily_topics.0', 'daily_topics.1']);
    try {
        $this->postJson('/api/v1/marketing/plans', ['brief' => 'Holiday logistics', 'daily_topics' => $topics])->assertStatus(502);
    } finally {
        Process::swap($process);
    }
    $failed = $this->getJson('/api/v1/marketing/plans')->assertOk()
        ->assertJsonPath('data.plans.0.status', 'failed')
        ->assertJsonPath('data.plans.0.failure_reason', 'The HTML layout could not be converted to a post image. Check Poppler and retry the plan.')
        ->json('data.plans.0.id');

    $plan = $this->postJson('/api/v1/marketing/plans/'.$failed.'/retry')->assertAccepted()
        ->assertJsonPath('data.status', 'ready')
        ->assertJsonPath('data.failure_reason', 'Discord rejected the bot token. Update it in Marketing Publishing settings, then retry delivery.')
        ->assertJsonPath('data.discord_status', 'failed')
        ->assertJsonPath('data.daily_topics', $topics)
        ->assertJsonPath('data.drafts.0.trend.topic', 'Freight planning')
        ->assertJsonPath('data.drafts.0.trend.url', 'https://news.google.com/rss/articles/test')
        ->assertJsonPath('data.drafts.4.has_image', true)
        ->assertJsonCount(5, 'data.drafts')
        ->json('data');
    expect(array_column($plan['drafts'], 'topic'))->toBe($topics);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/chat/completions'
        && json_decode($request['messages'][1]['content'], true)['daily_topics'] === $topics);
    $path = '/api/v1/marketing/plans/'.$plan['id'];
    $ids = array_column($plan['drafts'], 'id');

    $this->postJson($path.'/discord')->assertAccepted()->assertJsonPath('data.discord_status', 'sent')
        ->assertJsonPath('data.failure_reason', null);
    Http::assertSentCount(5);
    Http::assertSent(fn (Request $request): bool => $request->url() === $discordUrl
        && $request->hasHeader('Authorization', 'Bot test-bot-token')
        && str_contains($request->body(), 'day-5.jpg')
        && str_contains($request->body(), trim(json_encode('https://marketing.example.test/marketing?plan='.$plan['id'], JSON_THROW_ON_ERROR), '"')));
    $image = $this->get('/api/v1/marketing/drafts/'.$ids[0].'/image')->assertOk()->streamedContent();
    expect(array_slice(getimagesizefromstring($image), 0, 3))->toBe([1080, 1080, IMAGETYPE_JPEG]);
    $this->putJson($path.'/approval', ['draft_ids' => [$ids[0]]])->assertUnprocessable();
    $this->putJson($path.'/approval', ['draft_ids' => array_slice($ids, 0, 4)])->assertUnprocessable();
    $this->putJson($path.'/approval', ['draft_ids' => [$ids[3], $ids[0]]])->assertOk()
        ->assertJsonPath('data.approved_ids', [$ids[0], $ids[3]]);
    $this->putJson($path.'/approval', ['draft_ids' => [$ids[0], $ids[1]]])->assertConflict();
});

it('reviews individual Discord days and publishes them immediately or at their scheduled time', function (): void {
    Storage::fake('local');
    $this->company->forceFill(['name' => 'Cargo Rush'])->saveOrFail();
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 4)->setTime(18, 0));
    $channel = '123456789012345678';
    $reviewer = '222222222222222222';
    $page = '1234567890';
    config(['services.marketing.facebook_test_company_id' => null]);
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'test-quote-token',
        'services.marketing.quote_url' => 'https://www.cargorush-logistics.com/quote',
    ]);
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'sk-test-marketing', 'discord_token' => 'test-bot-token']);
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $this->putJson('/api/v1/marketing/plans/channel', ['channel_id' => $channel])->assertOk();

    $ideas = array_map(fn (int $day): array => [...$this->draftContent, 'topic' => 'Idea '.$day, 'caption' => 'Caption for day '.$day], range(1, 5));
    $response = fn (array $drafts): array => ['choices' => [['message' => ['content' => json_encode(['drafts' => $drafts])]]]];
    $discordUrl = 'https://discord.com/api/v10/channels/'.$channel.'/messages';
    $graph = 'https://graph.facebook.com/v27.0';
    $messages = Http::sequence();
    foreach (range(1, 7) as $day) {
        $messages->push(['id' => '12345678901234567'.$day]);
    }
    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel></channel></rss>'),
        PhilippinesTrends::LOGISTICS_RSS => Http::response('<rss><channel></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()->push($response($ideas))
            ->push($response([[...$this->draftContent, 'topic' => 'Replacement for day 2']]))
            ->push($response([[...$this->draftContent, 'topic' => 'Replacement for day 3', 'caption' => 'Fresh caption for the original day three slot']])),
        $discordUrl => $messages,
        $graph.'/me*' => Http::sequence()->push(['id' => '9999999999'])->push(['id' => $page])->push(['id' => $page])->push(['id' => $page])->push(['id' => $page]),
        $graph.'/'.$page.'/photos' => Http::sequence()->push(['post_id' => $page.'_456'])->push(['post_id' => $page.'_123'])->push(['post_id' => $page.'_789']),
    ]);

    $publishingPath = '/api/v1/marketing/plans/publishing';
    $settings = ['page_id' => $page, 'reviewer_id' => $reviewer];
    $credential = [...$settings, 'page_access_token' => 'test-page-token'];
    $this->getJson('/api/v1/marketing/plans')->assertOk()
        ->assertJsonPath('data.contact.email', 'cargorush.services@gmail.com')
        ->assertJsonPath('data.contact.website', 'https://www.cargorush-logistics.com/')
        ->assertJsonPath('data.publishing.publish_time', '09:00')
        ->assertJsonPath('data.publishing.enabled', false);
    $this->putJson($publishingPath, $credential)->assertUnprocessable()
        ->assertJsonValidationErrors('page_access_token')->assertDontSee('test-page-token');
    $this->putJson($publishingPath, $credential)->assertOk()
        ->assertJsonPath('data.has_token', true)->assertJsonPath('data.enabled', true)->assertDontSee('test-page-token');
    $profile = MarketingProfile::query()->firstOrFail();
    expect($profile->facebook_test_page_token)->toBe('test-page-token')
        ->and($profile->getRawOriginal('facebook_test_page_token'))->not->toBe('test-page-token');
    $this->putJson($publishingPath, [...$settings, 'publish_time' => '08:30'])->assertOk()
        ->assertJsonPath('data.publish_time', '08:30')->assertDontSee('test-page-token');
    $this->getJson('/api/v1/marketing/plans')->assertOk()
        ->assertJsonPath('data.publishing.reviewer_id', $reviewer)->assertDontSee('test-page-token');

    $drafts = $this->postJson('/api/v1/marketing/plans', [
        'brief' => 'December deliveries',
        'daily_topics' => [null, 'Securely loading pallets', null, null, null],
    ])->assertAccepted()
        ->assertJsonPath('data.discord_status', 'sent')->assertJsonCount(5, 'data.drafts')
        ->json('data.drafts');
    [$first, $second, $third] = MarketingDraft::query()->orderBy('plan_day')->get()->all();
    expect($first->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-05 08:30')
        ->and($second->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-06 08:30');
    Http::assertSent(fn (Request $request): bool => $request->url() === $discordUrl
        && str_contains($request->body(), 'cargorush.services@gmail.com')
        && str_contains($request->body(), '09175407488')
        && str_contains($request->body(), "marketing:{$first->id}:1:confirm")
        && str_contains($request->body(), "marketing:{$first->id}:1:post_now")
        && str_contains($request->body(), "marketing:{$first->id}:1:reject")
        && str_contains($request->body(), "marketing:{$first->id}:1:retry"));
    $originalImage = $third->image_path;
    $legacyImage = str_replace('-contact-v2.jpg', '-contact.jpg', $originalImage);
    Storage::disk('local')->move($originalImage, $legacyImage);
    $third->forceFill(['image_path' => $legacyImage])->saveOrFail();
    $image = $this->get('/api/v1/marketing/drafts/'.$third->id.'/image')->assertOk()->streamedContent();
    expect(getimagesizefromstring($image)[0])->toBe(1080)
        ->and($third->refresh()->image_path)->toBe($originalImage);

    $this->postJson('/api/v1/assistant/marketing/'.$first->id.'/review')->assertForbidden();
    $token = app(AssistantService::class)->issueToken();
    $this->app['auth']->forgetGuards();
    $this->withToken($token);
    $this->putJson($publishingPath, $settings)->assertForbidden();

    $review = fn (MarketingDraft $draft, string $action, array $overrides = []) => $this->postJson(
        '/api/v1/assistant/marketing/'.$draft->id.'/review',
        [...[
            'reviewer_id' => $reviewer,
            'channel_id' => $channel,
            'message_id' => $draft->discord_review_message_id,
            'revision' => $draft->review_revision,
            'action' => $action,
        ], ...$overrides],
    );
    $review($first, 'confirm', ['reviewer_id' => '333333333333333333'])->assertForbidden();
    $review($third, 'post_now', ['reviewer_id' => '333333333333333333'])->assertForbidden();
    $profile->update(['facebook_test_page_id' => '9999999999']);
    $review($first, 'confirm')->assertConflict()
        ->assertJsonPath('message', 'This plan belongs to a different Facebook Page. Create a new plan for the Page currently selected in Marketing.');
    $profile->update(['facebook_test_page_id' => $page]);
    $review($first, 'confirm', ['message_id' => $second->discord_review_message_id])->assertConflict()
        ->assertJsonPath('latest_review_message_id', $first->discord_review_message_id);
    $review($first, 'confirm')->assertOk()->assertJsonPath('data.status', 'scheduled');
    $review($first, 'confirm')->assertConflict();
    $review($second, 'reject')->assertOk()->assertJsonPath('data.status', 'rejected');
    $review($second, 'retry')->assertOk();
    $review($second, 'confirm')->assertConflict()
        ->assertJsonPath('latest_review_message_id', $second->fresh()->discord_review_message_id);
    expect($second->refresh()->topic)->toBe('Securely loading pallets')
        ->and($second->review_status)->toBe('pending')
        ->and($second->review_revision)->toBe(2)
        ->and($second->image_path)->toEndWith('day-2-v2-layout4-trucking-panel-contact-v2.jpg')
        ->and($second->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-06 08:30');
    expect(MarketingDraft::query()->findOrFail($drafts[2]['id'])->topic)->toBe('Idea 3');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/chat/completions'
        && json_decode($request['messages'][1]['content'], true)['daily_topics'] === ['Securely loading pallets']);

    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos');
    $originalSlot = $third->publish_at;
    Storage::disk('local')->move($originalImage, $legacyImage);
    $third->forceFill(['image_path' => $legacyImage])->saveOrFail();
    $review($third, 'post_now')->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.replacement_planned', true);
    $review($third, 'post_now')->assertConflict();
    expect($third->refresh()->facebook_post_id)->toBe($page.'_456')
        ->and($third->plan_day)->toBeNull()
        ->and($third->posted_now_day)->toBe(3)
        ->and($third->image_path)->toBe($originalImage)
        ->and($first->refresh()->review_status)->toBe('scheduled');
    $replacement = MarketingDraft::query()->where('replaces_draft_id', $third->id)->sole();
    expect($replacement->plan_day)->toBe(3)
        ->and($replacement->publish_at->equalTo($originalSlot))->toBeTrue()
        ->and($replacement->review_status)->toBe('pending')
        ->and($replacement->image_path)->not->toBe($originalImage);
    Http::assertSent(fn (Request $request): bool => $request->url() === $discordUrl
        && str_contains($request->body(), "marketing:{$replacement->id}:{$replacement->review_revision}:confirm"));
    Http::assertSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'
        && str_contains($request->body(), 'Caption for day 3')
        && str_contains($request->body(), "Visit our website: https://www.cargorush-logistics.com/\n")
        && str_contains($request->body(), 'Request a quote: https://www.cargorush-logistics.com/quote?utm_source=facebook')
        && str_contains($request->body(), 'utm_content='.$third->id)
        && ! str_contains($request->body(), '/marketing/click/')
        && str_contains($request->body(), 'cargorush.services@gmail.com')
        && str_contains($request->body(), '09175407488')
        && str_contains($request->body(), 'Zone 1C, Regency Road, Iponan, Cagayan de Oro City'));
    expect($third->refresh()->campaign_link_clicks)->toBeNull();
    $third->forceFill(['campaign_link_clicks' => 0])->saveOrFail();
    $websiteLink = app(MarketingLeadTracking::class)->clickUrl($third, 'website');
    $destination = app(MarketingLeadTracking::class)->destinations($third, $page)['website'];
    expect($destination)->toStartWith('https://www.cargorush-logistics.com/?')->toContain('utm_content='.$third->id);
    $this->get($websiteLink, ['Sec-Fetch-User' => '?1'])->assertRedirect($destination);
    expect($third->refresh()->campaign_link_clicks)->toBe(1);
    $this->travelTo($first->publish_at);
    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $second->id);
    expect($first->refresh()->facebook_post_id)->toBe($page.'_123')
        ->and($first->review_status)->toBe('published')
        ->and($second->refresh()->review_status)->toBe('pending')
        ->and(Http::recorded(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'))->toHaveCount(2);
    $review($replacement, 'confirm')->assertOk()->assertJsonPath('data.status', 'scheduled');
    $this->travelTo($originalSlot);
    PublishMarketingDraft::dispatchSync($this->company->id, $third->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $replacement->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $replacement->id);
    expect($third->refresh()->facebook_post_id)->toBe($page.'_456')
        ->and($replacement->refresh()->facebook_post_id)->toBe($page.'_789')
        ->and(MarketingDraft::query()->where('replaces_draft_id', $third->id)->count())->toBe(1)
        ->and(Http::recorded(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'))->toHaveCount(3);
    Http::assertSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'
        && str_contains($request->body(), 'Fresh caption for the original day three slot'));
});

it('attributes submitted quotes and Messenger messages to a published post only once', function (): void {
    $page = '842180178984507';
    $company = $this->company->id;
    config([
        'services.marketing.leads_company_id' => $company,
        'services.marketing.quote_webhook_token' => 'quote-test-secret',
        'services.marketing.messenger_verify_token' => 'verify-test-secret',
        'services.marketing.messenger_app_secret' => 'meta-test-secret',
        'services.marketing.facebook_test_company_id' => $company,
        'services.marketing.facebook_test_page_id' => $page,
        'services.marketing.facebook_test_page_token' => 'page-insights-token',
    ]);
    $plan = MarketingPlan::query()->create(['brand' => $this->brand, 'status' => 'ready',
        'discord_channel_id' => '123456789012345678', 'facebook_page_id' => $page]);
    $draft = $plan->drafts()->create(['topic' => 'Holiday deliveries', 'content' => $this->draftContent,
        'plan_day' => 1, 'review_status' => 'published']);
    $draft->forceFill(['facebook_post_id' => $page.'_123', 'campaign_link_clicks' => 0])->saveOrFail();
    $tracking = app(MarketingLeadTracking::class);
    $links = $tracking->destinations($draft, $page);
    expect($links['quote'])->toContain('utm_content='.$draft->id)
        ->and($links['messenger'])->toBe('https://m.me/'.$page.'?ref=cr_'.$draft->id);
    $quoteLink = $tracking->clickUrl($draft, 'quote');
    $this->get($quoteLink)->assertRedirect($links['quote']);
    $this->head($quoteLink, ['Sec-Fetch-User' => '?1'])->assertRedirect($links['quote']);
    $this->get(str_replace('/quote?', '/messenger?', $quoteLink), ['Sec-Fetch-User' => '?1'])->assertForbidden();
    expect($draft->refresh()->campaign_link_clicks)->toBe(0);
    $this->get($quoteLink, ['Sec-Fetch-User' => '?1'])->assertRedirect($links['quote']);
    $this->get($tracking->clickUrl($draft, 'messenger'), ['Sec-Fetch-User' => '?1'])->assertRedirect($links['messenger']);

    $insightsUrl = 'https://graph.facebook.com/v27.0/'.$draft->facebook_post_id.'/insights';
    Http::preventStrayRequests();
    Http::fake([$insightsUrl.'*' => function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $metric = $query['metric'] ?? null;

        return $metric === 'post_media_view'
            ? Http::response(['data' => [['name' => $metric, 'values' => [['value' => 120]]]]])
            : Http::response(['error' => ['message' => 'Metric unavailable']], 400);
    }]);
    SyncMarketingInsights::dispatchSync($company, $draft->id);

    $quoteUrl = '/api/v1/marketing/webhooks/quote';
    $quote = ['quote_reference' => 'QUOTE-123', 'utm_content' => $draft->id];
    $this->postJson($quoteUrl, $quote)->assertForbidden();
    $quoteHeader = ['Authorization' => 'Bearer quote-test-secret'];
    $lead = $this->postJson($quoteUrl, $quote, $quoteHeader)->assertOk()->assertJsonPath('data.attributed', true)->json('data.id');
    $this->postJson($quoteUrl, $quote, $quoteHeader)->assertOk()->assertJsonPath('data.id', $lead);
    $this->postJson($quoteUrl, ['quote_reference' => 'QUOTE-124'], $quoteHeader)
        ->assertOk()->assertJsonPath('data.attributed', false);

    $messengerUrl = '/api/v1/marketing/webhooks/messenger';
    $this->get($messengerUrl.'?hub.mode=subscribe&hub.challenge=122&hub.verify_token=wrong')->assertForbidden();
    expect($this->get($messengerUrl.'?hub.mode=subscribe&hub.challenge=122&hub.verify_token=verify-test-secret')
        ->assertOk()->getContent())->toBe('122');
    $deliver = function (array $event, string $secret = 'meta-test-secret') use ($messengerUrl, $page) {
        $payload = json_encode(['object' => 'page', 'entry' => [['id' => $page, 'messaging' => [$event]]]], JSON_THROW_ON_ERROR);

        return $this->call('POST', $messengerUrl, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        ], content: $payload);
    };
    $now = now()->getTimestampMs();
    $event = ['sender' => ['id' => '123456789'], 'recipient' => ['id' => $page], 'timestamp' => $now];
    $deliver([...$event, 'postback' => ['referral' => ['ref' => 'cr_'.$draft->id]]], 'wrong')->assertForbidden();
    $deliver([...$event, 'postback' => ['referral' => ['ref' => 'cr_'.$draft->id]]])->assertOk();
    $planUrl = '/api/v1/marketing/plans/'.$plan->id;
    $this->getJson($planUrl)->assertOk()->assertJsonPath('data.drafts.0.messenger_leads_count', 0);
    $message = [...$event, 'timestamp' => $now + 1000, 'message' => ['mid' => 'meta-test-message', 'text' => 'Please quote a delivery.']];
    $deliver($message)->assertOk();
    $deliver($message)->assertOk();
    $deliver([...$message, 'message' => ['mid' => 'meta-another-message']])->assertOk();
    $deliver([...$message, 'sender' => ['id' => '987654321'], 'message' => ['mid' => 'inbox-without-referral']])->assertOk();

    $this->getJson($planUrl)->assertOk()
        ->assertJsonPath('data.drafts.0.website_leads_count', 1)
        ->assertJsonPath('data.drafts.0.messenger_leads_count', 1)
        ->assertJsonPath('data.drafts.0.campaign_link_clicks', 2)
        ->assertJsonPath('data.drafts.0.facebook_views', 120)
        ->assertJsonPath('data.drafts.0.facebook_clicks', null);
    $this->getJson('/api/v1/marketing/plans')->assertOk()->assertJsonPath('data.unattributed_leads', 2);
    $leadUrl = '/api/v1/marketing/drafts/'.$draft->id.'/leads';
    $this->getJson($leadUrl)->assertOk()->assertJsonCount(2, 'data')->assertDontSee('Please quote a delivery.');

    $allLeads = '/api/v1/marketing/leads';
    $overview = '/api/v1/marketing/overview';
    $this->getJson($allLeads.'?per_page=2&page=2')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4)->assertJsonPath('meta.page', 2);
    $this->getJson($allLeads.'?channel=website&draft_id='.$draft->id)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reference', 'QUOTE-123')
        ->assertJsonPath('data.0.status', 'new')
        ->assertJsonPath('data.0.source.plan_id', $plan->id)
        ->assertJsonPath('data.0.source.topic', 'Holiday deliveries')
        ->assertJsonMissingPath('data.0.event_key');
    $this->getJson($allLeads.'?attribution=unattributed')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.source', null);
    $this->getJson($allLeads.'?channel=unknown')->assertUnprocessable();
    $this->getJson($overview)->assertOk()
        ->assertJsonPath('data.engagement.campaign_link_clicks', 2)
        ->assertJsonPath('data.engagement.facebook_views', 120)
        ->assertJsonPath('data.engagement.facebook_clicks', null)
        ->assertJsonPath('data.leads', ['total' => 4, 'website' => 2, 'messenger' => 2, 'unattributed' => 2])
        ->assertJsonPath('data.lead_intake.website.configured', true)
        ->assertJsonPath('data.lead_intake.messenger.configured', true)
        ->assertJsonPath('data.lead_intake.website.last_received_at', fn ($value) => is_string($value) && str_ends_with($value, 'Z'))
        ->assertJsonPath('data.lead_intake.messenger.last_received_at', fn ($value) => is_string($value) && str_ends_with($value, 'Z'))
        ->assertJsonPath('data.plans', 1)
        ->assertJsonPath('data.published_posts', 1)
        ->assertJsonPath('data.recent_plans.0.id', $plan->id);

    $other = $this->makeCompany('Other lead tracker');
    $otherAdmin = $this->asCompany($other, function () use ($other): User {
        app(CompanyProvisioner::class)->provision($other);

        return User::create(['name' => 'Other Admin', 'email' => 'other-leads@test.test', 'password' => 'password', 'role' => 'owner']);
    });
    $this->actingAs($otherAdmin)->getJson($leadUrl)->assertNotFound();
    $this->getJson($allLeads)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    $this->getJson($overview)->assertOk()->assertJsonPath('data.leads.total', 0)->assertJsonCount(0, 'data.recent_plans')
        ->assertJsonPath('data.lead_intake.website', ['configured' => false, 'last_received_at' => null])
        ->assertJsonPath('data.lead_intake.messenger', ['configured' => false, 'last_received_at' => null]);
});

it('creates and follows up on leads within the current company', function (): void {
    $path = '/api/v1/marketing/leads';
    $this->postJson($path, ['email' => 'bad-address'])
        ->assertUnprocessable()->assertJsonValidationErrors(['contact_name', 'email']);
    $id = $this->postJson($path, [
        'contact_name' => 'Maria Santos',
        'email' => 'maria@example.test',
        'phone' => '+63 912 345 6789',
        'reference' => 'MANUAL-1',
        'channel' => 'website',
    ])->assertCreated()
        ->assertJsonPath('data.channel', 'manual')
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.email', 'maria@example.test')
        ->assertJsonMissingPath('data.event_key')
        ->json('data.id');
    $this->patchJson($path.'/'.$id, ['status' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->patchJson($path.'/'.$id, ['contact_name' => null])->assertUnprocessable()->assertJsonValidationErrors('contact_name');
    $this->patchJson($path.'/'.$id, ['status' => 'contacted', 'notes' => 'Send a quote on Monday.'])
        ->assertOk()->assertJsonPath('data.status', 'contacted')->assertJsonPath('data.email', 'maria@example.test');
    $this->getJson($path.'?search=Santos&status=contacted&channel=manual')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.notes', 'Send a quote on Monday.');
    $this->getJson($path.'?status=new')->assertOk()->assertJsonCount(0, 'data');

    $tracked = app(MarketingLeadTracking::class)->quote('WEBSITE-1', null);
    $this->patchJson($path.'/'.$tracked->id, ['status' => 'qualified', 'contact_name' => 'Website customer', 'reference' => 'Changed'])
        ->assertOk()->assertJsonPath('data.channel', 'website')
        ->assertJsonPath('data.reference', 'WEBSITE-1')->assertJsonPath('data.status', 'qualified');

    $other = $this->makeCompany('Separate marketing company');
    $otherAdmin = $this->asCompany($other, function () use ($other): User {
        app(CompanyProvisioner::class)->provision($other);

        return User::create(['name' => 'Other Admin', 'email' => 'follow-up@test.test', 'password' => 'password', 'role' => 'owner']);
    });
    $this->actingAs($otherAdmin)->patchJson($path.'/'.$id, ['status' => 'lost'])->assertNotFound();
    $this->getJson($path.'?search=maria')->assertOk()->assertJsonCount(0, 'data');
});

it('saves, previews, replaces and removes an image on a marketing draft', function (): void {
    $disk = Storage::fake('local');
    $draft = MarketingDraft::query()->create(['topic' => 'Offer', 'content' => $this->draftContent]);
    $path = '/api/v1/marketing/drafts/'.$draft->id;

    $this->post($path, ['_method' => 'PUT', ...$this->draftContent, 'image' => UploadedFile::fake()->image('first.jpg')])
        ->assertOk()
        ->assertJsonPath('data.has_image', true)
        ->assertJsonMissingPath('data.image_path');
    $first = $draft->refresh()->image_path;
    $disk->assertExists($first);

    $this->get($path.'/image')->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');
    $this->putJson($path, $this->draftContent)->assertOk()->assertJsonPath('data.has_image', true);

    $this->post($path, ['_method' => 'PUT', ...$this->draftContent, 'image' => UploadedFile::fake()->image('next.png')])
        ->assertOk()
        ->assertJsonPath('data.has_image', true);
    $second = $draft->refresh()->image_path;
    $disk->assertMissing($first);
    $disk->assertExists($second);

    $this->post($path, ['_method' => 'PUT', ...$this->draftContent, 'image' => UploadedFile::fake()->create('script.svg')])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('image');

    $other = $this->makeCompany('Other Image Haulage');
    app(CompanyProvisioner::class)->provision($other);
    $otherAdmin = $this->asCompany($other, fn () => User::create([
        'name' => 'Other Image Admin', 'email' => 'other-image@test.test',
        'password' => 'password', 'role' => 'owner',
    ]));
    $this->actingAs($otherAdmin)->get($path.'/image')->assertNotFound();

    $this->actingAs($this->admin)->post($path, ['_method' => 'PUT', ...$this->draftContent, 'remove_image' => '1'])
        ->assertOk()
        ->assertJsonPath('data.has_image', false);
    $disk->assertMissing($second);
    $this->get($path.'/image')->assertNotFound();
});
