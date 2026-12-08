<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Marketing\Models\MarketingReel;
use Illuminate\Support\Carbon;

it('compares published posts by Philippine date and excludes drafts, undated items and other companies', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $owner = User::factory()->create(['role' => 'owner']);
    $plan = MarketingPlan::create(['brand' => [], 'daily_topics' => [], 'discord_channel_id' => '123456789012345678']);
    $post = fn (array $attributes) => new MarketingDraft([
        'topic' => 'Posting fixture', 'content' => [], 'review_status' => 'published', ...$attributes,
    ]);
    $post(['publish_at' => '2026-12-01 06:00:00'])->forceFill([
        'marketing_plan_id' => $plan->id,
        'published_at' => '2026-12-01 16:05:00', // Dec 2 in Manila, the first day of the current range.
    ])->save();
    $post(['publish_at' => '2026-12-02 05:00:00'])->forceFill(['marketing_plan_id' => $plan->id])->save();
    $post([])->forceFill(['published_at' => '2026-12-01 15:59:00'])->save();
    $post(['review_status' => 'scheduled', 'publish_at' => '2026-12-08 02:00:00'])->save();
    $post([])->save();
    $post([])->forceFill(['published_at' => '2026-12-08 12:00:00'])->save();
    (new MarketingReel(['ideas' => [], 'sources' => []]))->forceFill(['status' => 'published', 'published_at' => '2026-12-08 04:00:00'])->save();
    $this->asCompany($this->makeCompany('Other publishing company'), fn () => $post([
        'publish_at' => '2026-12-02 05:00:00',
    ])->save());

    $this->actingAs($owner)->getJson('/api/v1/marketing/analytics?days=7')
        ->assertOk()
        ->assertJsonCount(7, 'data.posting.current')
        ->assertJsonCount(7, 'data.posting.previous')
        ->assertJsonPath('data.posting.current.0', ['date' => '2026-12-02', 'campaign_posts' => 2, 'single_posts' => 0, 'reels' => 0])
        ->assertJsonPath('data.posting.current.1', ['date' => '2026-12-03', 'campaign_posts' => 0, 'single_posts' => 0, 'reels' => 0])
        ->assertJsonPath('data.posting.current.6', ['date' => '2026-12-08', 'campaign_posts' => 0, 'single_posts' => 0, 'reels' => 1])
        ->assertJsonPath('data.posting.previous.6', ['date' => '2026-12-01', 'campaign_posts' => 0, 'single_posts' => 1, 'reels' => 0])
        ->assertJsonPath('data.posting.estimated_posts', 1)
        ->assertJsonPath('data.posting.undated_posts', 1);
});
