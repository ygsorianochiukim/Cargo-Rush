<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Jobs\PublishMarketingDraft;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\PhilippinesTrends;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    app(CompanyProvisioner::class)->provision($this->company);
    $this->admin = User::create([
        'name' => 'Marketing Admin', 'email' => 'marketing@test.test',
        'password' => 'password', 'role' => 'administrator',
    ]);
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

it('uses the saved brand and a current trend to generate editable drafts without exposing the key', function (): void {
    $key = 'sk-test-marketing-key';
    $this->putJson('/api/v1/assistant/settings', ['llm_provider' => 'openai', 'api_key' => $key])->assertOk();
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();

    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel><item><title>Retail deliveries</title></item></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['drafts' => [
                [...$this->draftContent, 'trend_index' => 0],
                [...$this->draftContent, 'hook' => 'Shipping this weekend?', 'trend_index' => null],
            ]], JSON_THROW_ON_ERROR)]]],
        ]),
    ]);

    $created = $this->postJson('/api/v1/marketing/drafts', [
        'topic' => 'Weekend hauling', 'use_trends' => true,
    ])->assertCreated()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.trend.topic', 'Retail deliveries')
        ->assertJsonPath('data.1.trend', null)
        ->assertJsonMissingPath('data.0.company_id');

    Http::assertSent(function (Request $request) use ($key): bool {
        if ($request->url() !== 'https://api.openai.com/v1/chat/completions') {
            return false;
        }

        $brief = json_decode($request['messages'][1]['content'], true);

        return $request->hasHeader('Authorization', 'Bearer '.$key)
            && $brief['brand']['mission'] === $this->brand['mission']
            && $brief['post_topic'] === 'Weekend hauling'
            && $brief['philippines_search_topics'] === ['Retail deliveries'];
    });

    $id = $created->json('data.0.id');
    $this->putJson('/api/v1/marketing/drafts/'.$id, [...$this->draftContent, 'hook' => 'Ready to ship?'])
        ->assertOk()
        ->assertJsonPath('data.content.hook', 'Ready to ship?');

    $dashboard = $this->getJson('/api/v1/marketing')->assertOk()
        ->assertJsonPath('data.ai_configured', true)
        ->assertJsonCount(2, 'data.drafts');
    expect($dashboard->getContent())->not->toContain($key);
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
        'password' => 'password', 'role' => 'administrator',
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
    $this->getJson($check)->assertStatus(502)->assertJsonPath('message', 'Discord rejected the bot token. Update it in Assistant Settings, then retry delivery.');
    $this->getJson($check)->assertStatus(502)->assertJsonPath('message', 'The bot cannot access this Discord channel. Grant it View Channel and retry.');
    $this->getJson($check)->assertUnprocessable();
    $this->getJson($check)->assertOk()->assertJsonPath('data.accessible', true);
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === $url
        && $request->hasHeader('Authorization', 'Bot test-bot-token'));
});

it('generates five illustrated posts, sends the Discord review, and approves only two or three posts', function (): void {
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
    try {
        $this->postJson('/api/v1/marketing/plans', ['brief' => 'Holiday logistics'])->assertStatus(502);
    } finally {
        Process::swap($process);
    }
    $failed = $this->getJson('/api/v1/marketing/plans')->assertOk()
        ->assertJsonPath('data.plans.0.status', 'failed')
        ->assertJsonPath('data.plans.0.failure_reason', 'The HTML layout could not be converted to a post image. Check Poppler and retry the plan.')
        ->json('data.plans.0.id');

    $plan = $this->postJson('/api/v1/marketing/plans/'.$failed.'/retry')->assertAccepted()
        ->assertJsonPath('data.status', 'ready')
        ->assertJsonPath('data.failure_reason', 'Discord rejected the bot token. Update it in Assistant Settings, then retry delivery.')
        ->assertJsonPath('data.discord_status', 'failed')
        ->assertJsonPath('data.drafts.0.trend.topic', 'Freight planning')
        ->assertJsonPath('data.drafts.0.trend.url', 'https://news.google.com/rss/articles/test')
        ->assertJsonPath('data.drafts.4.has_image', true)
        ->assertJsonCount(5, 'data.drafts')
        ->json('data');
    $path = '/api/v1/marketing/plans/'.$plan['id'];
    $ids = array_column($plan['drafts'], 'id');

    $this->postJson($path.'/discord')->assertAccepted()->assertJsonPath('data.discord_status', 'sent')
        ->assertJsonPath('data.failure_reason', null);
    Http::assertSentCount(5);
    Http::assertSent(fn (Request $request): bool => $request->url() === $discordUrl
        && $request->hasHeader('Authorization', 'Bot test-bot-token')
        && str_contains($request->body(), 'day-5.jpg')
        && str_contains($request->body(), '/marketing?plan='.$plan['id']));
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
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 4)->setTime(18, 0));
    $channel = '123456789012345678';
    $reviewer = '222222222222222222';
    $page = '1234567890';
    config(['services.marketing.facebook_test_company_id' => null]);
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'sk-test-marketing', 'discord_token' => 'test-bot-token']);
    $this->putJson('/api/v1/marketing/brand', $this->brand)->assertOk();
    $this->putJson('/api/v1/marketing/plans/channel', ['channel_id' => $channel])->assertOk();

    $ideas = array_map(fn (int $day): array => [...$this->draftContent, 'topic' => 'Idea '.$day, 'caption' => 'Caption for day '.$day], range(1, 5));
    $response = fn (array $drafts): array => ['choices' => [['message' => ['content' => json_encode(['drafts' => $drafts])]]]];
    $discordUrl = 'https://discord.com/api/v10/channels/'.$channel.'/messages';
    $graph = 'https://graph.facebook.com/v27.0';
    $messages = Http::sequence();
    foreach (range(1, 6) as $day) {
        $messages->push(['id' => '12345678901234567'.$day]);
    }
    Http::preventStrayRequests();
    Http::fake([
        PhilippinesTrends::RSS => Http::response('<rss><channel></channel></rss>'),
        PhilippinesTrends::LOGISTICS_RSS => Http::response('<rss><channel></channel></rss>'),
        'https://api.openai.com/v1/chat/completions' => Http::sequence()->push($response($ideas))
            ->push($response([[...$this->draftContent, 'topic' => 'Replacement for day 2']])),
        $discordUrl => $messages,
        $graph.'/me*' => Http::sequence()->push(['id' => '9999999999'])->push(['id' => $page])->push(['id' => $page])->push(['id' => $page]),
        $graph.'/'.$page.'/photos' => Http::sequence()->push(['post_id' => $page.'_456'])->push(['post_id' => $page.'_123']),
    ]);

    $publishingPath = '/api/v1/marketing/plans/publishing';
    $settings = ['page_id' => $page, 'reviewer_id' => $reviewer];
    $credential = [...$settings, 'page_access_token' => 'test-page-token'];
    $this->getJson('/api/v1/marketing/plans')->assertOk()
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

    $drafts = $this->postJson('/api/v1/marketing/plans', ['brief' => 'December deliveries'])->assertAccepted()
        ->assertJsonPath('data.discord_status', 'sent')->assertJsonCount(5, 'data.drafts')
        ->json('data.drafts');
    [$first, $second, $third] = MarketingDraft::query()->orderBy('plan_day')->get()->all();
    expect($first->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-05 08:30')
        ->and($second->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-06 08:30');
    Http::assertSent(fn (Request $request): bool => $request->url() === $discordUrl
        && str_contains($request->body(), "marketing:{$first->id}:1:confirm")
        && str_contains($request->body(), "marketing:{$first->id}:1:post_now")
        && str_contains($request->body(), "marketing:{$first->id}:1:reject")
        && str_contains($request->body(), "marketing:{$first->id}:1:retry"));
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
    $review($first, 'confirm', ['message_id' => $second->discord_review_message_id])->assertConflict();
    $review($first, 'confirm')->assertOk()->assertJsonPath('data.status', 'scheduled');
    $review($first, 'confirm')->assertConflict();
    $review($second, 'reject')->assertOk()->assertJsonPath('data.status', 'rejected');
    $review($second, 'retry')->assertOk();
    $review($second, 'confirm')->assertConflict();
    expect($second->refresh()->topic)->toBe('Replacement for day 2')
        ->and($second->review_status)->toBe('pending')
        ->and($second->review_revision)->toBe(2)
        ->and($second->image_path)->toEndWith('day-2-v2.jpg')
        ->and($second->publish_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-06 08:30');
    expect(MarketingDraft::query()->findOrFail($drafts[2]['id'])->topic)->toBe('Idea 3');

    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos');
    $review($third, 'post_now')->assertOk()->assertJsonPath('data.status', 'published');
    $review($third, 'post_now')->assertConflict();
    expect($third->refresh()->facebook_post_id)->toBe($page.'_456')
        ->and($first->refresh()->review_status)->toBe('scheduled');
    Http::assertSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'
        && str_contains($request->body(), 'Caption for day 3'));
    $this->travelTo($first->publish_at);
    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $first->id);
    PublishMarketingDraft::dispatchSync($this->company->id, $second->id);
    expect($first->refresh()->facebook_post_id)->toBe($page.'_123')
        ->and($first->review_status)->toBe('published')
        ->and($second->refresh()->review_status)->toBe('pending')
        ->and(Http::recorded(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/photos'))->toHaveCount(2);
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
        'password' => 'password', 'role' => 'administrator',
    ]));
    $this->actingAs($otherAdmin)->get($path.'/image')->assertNotFound();

    $this->actingAs($this->admin)->post($path, ['_method' => 'PUT', ...$this->draftContent, 'remove_image' => '1'])
        ->assertOk()
        ->assertJsonPath('data.has_image', false);
    $disk->assertMissing($second);
    $this->get($path.'/image')->assertNotFound();
});
