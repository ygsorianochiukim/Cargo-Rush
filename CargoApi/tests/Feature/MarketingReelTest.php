<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingReel;
use App\Domain\Marketing\Services\MarketingReelVideo;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    app(CompanyProvisioner::class)->provision($this->company);
    $this->actingAs(User::create([
        'name' => 'Reel admin', 'email' => 'reels@test.test', 'password' => 'password', 'role' => 'administrator',
    ]));
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key']);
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
