<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Models\MarketingReel;
use App\Domain\Marketing\Services\MarketingReelVideo;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    app(CompanyProvisioner::class)->provision($this->company);
    $admin = User::create([
        'name' => 'Reel admin', 'email' => 'reels@test.test', 'password' => 'password', 'role' => 'administrator',
    ]);
    $admin->forceFill(['portal_access' => ['marketing' => true]])->save();
    $this->actingAs($admin);
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key']);
});

it('keeps saved reels and Publishing settings accessible while unreadable credentials are replaced', function (): void {
    $oldEncrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
    AssistantSetting::query()->toBase()->update([
        'llm_api_key' => $oldEncrypter->encryptString('old-test-key'),
        'discord_token' => $oldEncrypter->encryptString('old-discord-token'),
    ]);
    $page = ['page_id' => '1234567890', 'reviewer_id' => '123456789012345678'];
    $profile = MarketingProfile::query()->create([
        'brand' => [], 'facebook_test_page_id' => $page['page_id'], 'discord_reviewer_id' => $page['reviewer_id'],
    ]);
    MarketingProfile::query()->whereKey($profile->id)->toBase()
        ->update(['facebook_test_page_token' => $oldEncrypter->encryptString('old-page-token')]);
    $reel = MarketingReel::query()->create([
        'ideas' => [['topic' => 'Loading tips', 'hook' => 'Start with the heaviest boxes.']],
        'sources' => [],
    ]);
    Http::preventStrayRequests();
    Http::fake(['https://graph.facebook.com/v27.0/me*' => Http::response(['id' => $page['page_id']])]);

    $base = '/api/v1/marketing/reels';
    $this->getJson($base)->assertOk()
        ->assertJsonPath('data.ai_configured', false)
        ->assertJsonPath('data.reels.data.0.id', $reel->id);
    $this->postJson($base, ['brief' => 'Share practical loading tips.'])
        ->assertUnprocessable()->assertJsonValidationErrors('generation');
    $this->postJson($base.'/'.$reel->id.'/idea', ['revision' => 0, 'idea_index' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('generation');
    $this->getJson('/api/v1/marketing/plans')->assertOk()
        ->assertJsonPath('data.text_configured', false)
        ->assertJsonPath('data.discord_configured', false)
        ->assertJsonPath('data.publishing.has_token', false)
        ->assertJsonPath('data.publishing.token_needs_replacement', true);
    Http::assertNothingSent();

    $settings = '/api/v1/assistant/settings';
    $this->getJson($settings)->assertOk()->assertJsonPath('data.key_needs_replacement', true);
    $this->putJson($settings, ['api_key' => 'replacement-test-key'])->assertOk()
        ->assertJsonPath('data.has_key', true)
        ->assertJsonPath('data.key_needs_replacement', false);
    $this->getJson($base)->assertOk()->assertJsonPath('data.ai_configured', true);

    $this->putJson('/api/v1/marketing/plans/publishing', [...$page, 'page_access_token' => 'replacement-page-token'])
        ->assertOk()->assertJsonPath('data.token_needs_replacement', false)
        ->assertJsonPath('data.enabled', true)->assertDontSee('replacement-page-token');
});

it('enforces reel approvals, limits media to the company, and carries the review into new ideas', function (): void {
    $ideas = array_map(fn (int $index): array => ['topic' => "Logistics topic {$index}", 'hook' => "Opening line {$index}"], range(1, 6));
    $scenes = [
        ['caption' => 'A placeholder', 'visual' => 'highway'],
        ['caption' => 'Measure the full load before choosing a truck.', 'visual' => 'depot'],
        ['caption' => 'Ask our team about your next booking.', 'visual' => 'provincial'],
    ];
    $provider = 'https://api.openai.com/v1/chat/completions';
    $respond = fn (array $content) => Http::response(['choices' => [['message' => ['content' => json_encode($content)]]]]);
    Http::fake([$provider => Http::sequence()->pushResponse($respond(['ideas' => $ideas]))
        ->pushResponse($respond(['scenes' => $scenes]))->pushResponse($respond(['ideas' => $ideas]))]);
    Storage::fake('local');
    $video = Mockery::mock(MarketingReelVideo::class);
    $video->shouldReceive('available')->andReturn(true);
    $video->shouldReceive('render')->once()->andReturnUsing(
        fn (MarketingReel $reel, string $company, string $renderId) => Storage::disk('local')->put($reel->renderDirectory($renderId).'/reel.mp4', 'encoded preview'),
    );
    app()->instance(MarketingReelVideo::class, $video);

    $base = '/api/v1/marketing/reels';
    $draft = $this->postJson($base, ['brief' => 'Use our own fleet photos.'])
        ->assertCreated()->assertJsonPath('data.status', 'ideas')->json('data');
    $url = $base.'/'.$draft['id'];
    $foreign = $this->asCompany($this->makeCompany('Another carrier'),
        fn () => MarketingReel::create(['ideas' => $ideas, 'sources' => []]));
    $this->getJson($base.'/'.$foreign->id)->assertNotFound();
    $this->getJson($base.'/'.$foreign->id.'/video')->assertNotFound();
    $this->getJson($base)->assertOk()->assertJsonMissing(['id' => $foreign->id]);

    $this->postJson($url.'/render', ['revision' => 0])->assertConflict();
    $script = $this->postJson($url.'/idea', ['revision' => 0, 'idea_index' => 1])->assertOk()
        ->assertJsonPath('data.scenes.0.caption', $ideas[1]['hook'])->json('data');
    $this->postJson($url.'/script', ['revision' => 0, 'scenes' => $script['scenes']])->assertConflict();
    $approvedScript = $this->postJson($url.'/script', ['revision' => $script['revision'], 'scenes' => $script['scenes']])
        ->assertOk()->assertJsonPath('data.status', 'script_approved')->json('data');
    $preview = $this->postJson($url.'/render', ['revision' => $approvedScript['revision']])
        ->assertAccepted()->assertJsonPath('data.status', 'preview')->json('data');
    $this->get($url.'/video')->assertOk()->assertHeader('Content-Type', 'video/mp4');
    $this->getJson($url.'/download')->assertConflict();
    $videoApproved = $this->postJson($url.'/approve', ['revision' => $preview['revision']])
        ->assertOk()->assertJsonPath('data.status', 'approved')->json('data');
    $this->get($url.'/download')->assertOk()->assertDownload('cargo-reel-'.$draft['id'].'.mp4');

    $published = $this->postJson($url.'/published', ['revision' => $videoApproved['revision'], 'published_url' => 'https://example.com/reel'])
        ->assertOk()->assertJsonPath('data.status', 'published')->json('data');
    $review = ['revision' => $published['revision'], 'views' => 200, 'shares' => 3, 'retention' => 55.5, 'lesson' => 'Show the trailer in the opening shot.'];
    $this->postJson($url.'/review', $review)->assertConflict();
    $this->travel(7)->days();
    $this->postJson($url.'/review', $review)->assertOk()->assertJsonPath('data.review.retention', 55.5);
    $this->postJson($base, ['brief' => 'Truck loading for local businesses.'])->assertCreated();
    Http::assertSent(fn ($request): bool => str_contains($request['messages'][1]['content'] ?? '', $review['lesson']));
    Http::assertSent(fn ($request): bool => str_contains($request['messages'][1]['content'] ?? '', 'Use our own fleet photos.'));
});

it('stores sample pictures privately and lets the creative prompt use them in reel scenes', function (): void {
    Storage::fake('local');
    $ideas = array_map(fn (int $index): array => ['topic' => "Fleet topic {$index}", 'hook' => "Fleet hook {$index}"], range(1, 6));
    $scenes = [
        ['caption' => $ideas[0]['hook'], 'visual' => 'photo-1'],
        ['caption' => 'Meet our driver.', 'visual' => 'photo-2'],
        ['caption' => 'Ask about your next pickup.', 'visual' => 'depot'],
    ];
    $response = fn (array $data) => ['choices' => [['message' => ['content' => json_encode($data)]]]];
    Http::preventStrayRequests();
    Http::fake(['https://api.openai.com/v1/chat/completions' => Http::sequence()
        ->push($response(['ideas' => array_slice($ideas, 0, 5)]))
        ->push($response(['ideas' => array_map(fn (array $idea): array => [
            'topic' => ' '.$idea['topic'].' ', 'hook' => $idea['hook'], 'notes' => 'Unexpected extra field',
        ], $ideas)]))
        ->push($response(['scenes' => [
            $scenes[0], ['caption' => $scenes[1]['caption'], 'visual' => 'photo-3'], $scenes[2],
        ]]))
        ->push($response(['scenes' => [
            $scenes[0], ['caption' => $scenes[1]['caption'], 'visual' => 'Photo 2'], $scenes[2],
        ]]))]);

    $base = '/api/v1/marketing/reels';
    $headers = ['Accept' => 'application/json'];
    $prompt = 'Create a driver spotlight and use photo 1 for the truck.';
    $this->post($base, ['brief' => $prompt, 'photos' => [UploadedFile::fake()->create('notes.txt')]], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('photos.0');
    $draft = $this->post($base, [
        'brief' => $prompt,
        'use_trends' => '0',
        'photos' => [UploadedFile::fake()->image('truck.jpg'), UploadedFile::fake()->image('driver.png')],
    ], $headers)->assertCreated()->assertJsonPath('data.photos', ['truck.jpg', 'driver.png'])
        ->assertJsonPath('data.ideas', $ideas)->json('data');
    $reel = MarketingReel::query()->findOrFail($draft['id']);
    Storage::disk('local')->assertExists([$reel->photoDirectory().'/photo-1', $reel->photoDirectory().'/photo-2']);

    $script = $this->postJson($base.'/'.$draft['id'].'/idea', ['revision' => 0, 'idea_index' => 0])
        ->assertOk()->assertJsonPath('data.scenes', $scenes)->json('data');
    Http::assertSent(fn (Request $request): bool => str_contains($request['messages'][1]['content'] ?? '', '"photo-2"')
        && str_contains($request['messages'][1]['content'] ?? '', $prompt));
    Http::assertSent(fn (Request $request): bool => str_contains($request['messages'][0]['content'] ?? '', '"ideas":["Size"]')
        && $request['max_completion_tokens'] === 4000);
    Http::assertSent(fn (Request $request): bool => str_contains($request['messages'][0]['content'] ?? '', '"scenes.1.visual":["In"]')
        && $request['max_completion_tokens'] === 4000);
    Http::assertSentCount(4);
    $invalidScenes = $scenes;
    $invalidScenes[0]['visual'] = 'photo-3';
    $this->postJson($base.'/'.$draft['id'].'/script', ['revision' => $script['revision'], 'scenes' => $invalidScenes])
        ->assertUnprocessable()->assertJsonValidationErrors('scenes.0.visual');
    $this->postJson($base.'/'.$draft['id'].'/script', ['revision' => $script['revision'], 'scenes' => $scenes])
        ->assertOk()->assertJsonPath('data.status', 'script_approved');
});

it('stops after a correction attempt when the provider still cannot generate ideas', function (): void {
    Http::preventStrayRequests();
    Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response([
        'choices' => [['message' => ['content' => '{"ideas":[]}']]],
    ])]);

    $this->postJson('/api/v1/marketing/reels', ['brief' => 'Introduce our fleet.'])
        ->assertStatus(502)
        ->assertJsonPath('message', 'The AI provider did not return six usable reel ideas. Try a shorter prompt or check the model in Publishing settings.');
    Http::assertSentCount(2);
    expect(MarketingReel::query()->count())->toBe(0);
});

it('lets an unpublished approved reel change photo motion and render with studio music', function (): void {
    $disk = Storage::fake('local');
    $reel = MarketingReel::query()->create([
        'ideas' => [['topic' => 'Meet our driver']], 'sources' => [], 'photos' => ['driver.jpg'],
    ]);
    $scenes = [
        ['caption' => 'Meet our driver.', 'visual' => 'photo-1', 'motion' => 'pan_left'],
        ['caption' => 'Here is the truck.', 'visual' => 'highway', 'motion' => 'zoom_out'],
        ['caption' => 'Ask about your next pickup.', 'visual' => 'depot'],
    ];
    $reel->forceFill(['status' => 'approved', 'idea_index' => 0, 'scenes' => $scenes])->save();
    $disk->put($reel->photoDirectory().'/photo-1', 'reference image');
    $video = Mockery::mock(MarketingReelVideo::class);
    $video->shouldReceive('available')->andReturn(true);
    $video->shouldReceive('render')->once()->andReturnUsing(function (MarketingReel $queued, string $company, string $renderId) use ($disk): void {
        $directory = $queued->renderDirectory($renderId);
        $disk->assertExists($directory.'/'.MarketingReelVideo::MUSIC_FILE);
        $disk->assertExists($queued->photoDirectory().'/photo-1');
        $disk->put($directory.'/reel.mp4', 'animated preview');
    });
    app()->instance(MarketingReelVideo::class, $video);

    $base = '/api/v1/marketing/reels/'.$reel->id;
    $invalid = $scenes;
    $invalid[0]['motion'] = 'invalid';
    $this->postJson($base.'/script', ['revision' => 0, 'scenes' => $invalid])
        ->assertUnprocessable()->assertJsonValidationErrors('scenes.0.motion');
    $script = $this->postJson($base.'/script', ['revision' => 0, 'scenes' => $scenes])
        ->assertOk()->assertJsonPath('data.scenes', $scenes)->json('data');
    $preview = $this->post($base.'/render', [
        'revision' => (string) $script['revision'], 'music' => '1',
    ], ['Accept' => 'application/json'])->assertAccepted()->assertJsonPath('data.status', 'preview');
    $this->postJson($base.'/facebook', ['revision' => $preview->json('data.revision')])->assertConflict();
});

it('posts an approved MP4 to the chosen Facebook Page and keeps an uncertain attempt from being posted twice', function (): void {
    Storage::fake('local');
    $page = '1234567890';
    $video = '123450000001';
    $graph = 'https://graph.facebook.com/v27.0';
    $upload = 'https://rupload.facebook.com/video-upload/v27.0/'.$video;
    MarketingProfile::query()->create(['brand' => [], 'facebook_test_page_id' => $page, 'facebook_test_page_token' => 'page-token']);
    $reel = MarketingReel::query()->create(['ideas' => [['topic' => 'Meet our driver']], 'sources' => []]);
    $reel->forceFill(['idea_index' => 0, 'render_id' => (string) Str::ulid()])->save();
    Storage::disk('local')->put($reel->videoFile(), 'encoded preview');
    Http::preventStrayRequests();
    Http::fake([
        $graph.'/me*' => Http::response(['id' => $page]),
        $graph.'/'.$page.'/video_reels' => Http::sequence()
            ->push(['video_id' => $video, 'upload_url' => $upload])
            ->pushStatus(503),
        $upload => function (Request $request) {
            expect($request->hasHeader('Authorization', 'OAuth page-token'))->toBeTrue()
                ->and($request->hasHeader('file_size', '15'))->toBeTrue()
                ->and($request->body())->toBe('encoded preview');

            return Http::response(['success' => true]);
        },
        $graph.'/'.$video.'?*' => Http::sequence()
            ->push(['status' => ['publishing_phase' => ['status' => 'in_progress']]])
            ->push(['status' => ['publishing_phase' => ['status' => 'complete', 'publish_status' => 'published']]]),
    ]);

    $base = '/api/v1/marketing/reels/'.$reel->id;
    $input = ['revision' => 0, 'page_id' => $page, 'caption' => 'Meet our Cargo Rush driver.'];
    $this->postJson($base.'/facebook', $input)->assertConflict();
    $reel->forceFill(['status' => 'approved'])->save();
    $this->postJson($base.'/facebook', [...$input, 'page_id' => '9999999999'])->assertConflict();
    Http::assertNothingSent();
    $posting = $this->postJson($base.'/facebook', $input)->assertAccepted()
        ->assertJsonPath('data.status', 'facebook_processing')
        ->assertJsonPath('data.published_at', null)
        ->assertJsonMissingPath('data.facebook_video_id')->json('data');
    Http::assertSent(fn (Request $request): bool => $request->url() === $graph.'/'.$page.'/video_reels'
        && ($request['upload_phase'] ?? null) === 'finish' && $request['video_state'] === 'PUBLISHED'
        && $request['description'] === $input['caption']);
    $this->postJson($base.'/facebook', [...$input, 'revision' => $posting['revision']])->assertConflict();
    $this->postJson($base.'/published', ['revision' => $posting['revision']])->assertConflict();
    $this->postJson($base.'/facebook-status', ['revision' => $posting['revision']])->assertOk()
        ->assertJsonPath('data.status', 'facebook_processing');
    $this->postJson($base.'/facebook-status', ['revision' => $posting['revision']])->assertOk()
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.published_url', 'https://www.facebook.com/reel/'.$video);
    Http::assertSentCount(6);
});
