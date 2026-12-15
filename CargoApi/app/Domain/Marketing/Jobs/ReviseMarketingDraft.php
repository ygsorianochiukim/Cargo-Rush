<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingDiscord;
use App\Domain\Marketing\Services\MarketingGenerator;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ReviseMarketingDraft implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 300;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $companyId,
        public readonly string $draftId,
        public readonly int $revision,
        public readonly string $previousStatus,
    ) {}

    public function uniqueId(): string
    {
        return $this->draftId.':'.$this->revision;
    }

    public function handle(Tenant $tenant, MarketingGenerator $generator, MarketingImages $images, MarketingDiscord $discord): void
    {
        $tenant->use($this->companyId, function () use ($tenant, $generator, $images, $discord): void {
            $newSlot = $this->previousStatus === 'replacement_queued';
            if ($newSlot && ! MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'replacement_queued')
                ->where('review_revision', $this->revision)->update(['review_status' => 'retrying'])) {
                return;
            }
            $draft = MarketingDraft::query()->with('plan')->whereKey($this->draftId)
                ->where('review_status', 'retrying')->where('review_revision', $this->revision)->first();
            $company = $tenant->company();
            if ($draft === null || $company === null) {
                return;
            }
            if ($newSlot && $draft->publish_at->lte(now())) {
                $draft->update(['review_status' => 'missed']);

                return;
            }
            $plan = $draft->plan;
            $settings = AssistantSetting::query()->first();
            if ($plan?->status !== 'ready' || blank($settings?->discord_token)
                || MarketingProfile::query()->value('discord_channel_id') !== $plan->discord_channel_id) {
                throw new RuntimeException('The Discord review configuration changed.');
            }

            $publishedCaptions = $draft->replaces_draft_id === null
                ? collect()
                : $plan->drafts()->where('posted_now_day', $draft->plan_day)->where('review_status', 'published')
                    ->get(['content'])->pluck('content.caption');
            $brief = json_encode([
                'campaign' => $plan->brief,
                'day' => $plan->dayForSlot($draft->plan_day),
                'previous_topic' => $draft->topic,
                'previous_caption' => $draft->content['caption'],
                ...($publishedCaptions->isNotEmpty() ? [
                    'published_captions' => $publishedCaptions->all(),
                    'replacement_reason' => 'These captions already went live early. Write a fresh hook and caption for the scheduled slot.',
                ] : []),
                'other_topics' => $plan->drafts()->where('id', '!=', $draft->id)->pluck('topic')->all(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $afternoon = $plan->isAfternoonSlot($draft->plan_day);
            $topics = $afternoon ? $plan->afternoon_topics : $plan->daily_topics;
            $assignedTopic = $topics[$plan->dayForSlot($draft->plan_day) - 1] ?? null;
            [$replacement] = $generator->generate($settings, $company->name, $plan->brand, $brief, true,
                plan: true, revision: true, dailyTopics: $assignedTopic === null ? [] : [$assignedTopic], afternoon: $afternoon);
            $caption = Str::lower(Str::squish($replacement['content']['caption']));
            if ($publishedCaptions->contains(fn (string $published): bool => Str::lower(Str::squish($published)) === $caption)) {
                throw new RuntimeException('The generated caption repeats the post that went live early.');
            }
            $draft->fill($replacement)->forceFill([
                'review_revision' => $this->revision + 1,
                'review_status' => 'pending',
                'discord_review_message_id' => null,
            ]);
            $draft->image_path = $images->storeGraphic($company, $plan, $draft);
            if ($newSlot && $draft->publish_at->lte(now())) {
                MarketingDraft::query()->whereKey($draft->id)->update(['review_status' => 'missed']);

                return;
            }
            $discord->sendDraft($plan, $draft, $settings->discord_token);
        });
    }

    public function failed(?Throwable $error): void
    {
        app(Tenant::class)->use($this->companyId, function (): void {
            MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'retrying')
                ->where('review_revision', $this->revision)->update([
                    'review_status' => $this->previousStatus === 'replacement_queued' ? 'replacement_failed' : $this->previousStatus,
                ]);
        });
    }
}
