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
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class ReviseMarketingDraft implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $companyId,
        public readonly string $draftId,
        public readonly int $revision,
        public readonly string $previousStatus,
    ) {}

    public function handle(Tenant $tenant, MarketingGenerator $generator, MarketingImages $images, MarketingDiscord $discord): void
    {
        $tenant->use($this->companyId, function () use ($tenant, $generator, $images, $discord): void {
            $draft = MarketingDraft::query()->with('plan')->whereKey($this->draftId)
                ->where('review_status', 'retrying')->where('review_revision', $this->revision)->first();
            $company = $tenant->company();
            if ($draft === null || $company === null) {
                return;
            }
            $plan = $draft->plan;
            $settings = AssistantSetting::query()->first();
            if ($plan === null || blank($settings?->discord_token)
                || MarketingProfile::query()->value('discord_channel_id') !== $plan->discord_channel_id) {
                throw new RuntimeException('The Discord review configuration changed.');
            }

            $brief = json_encode([
                'campaign' => $plan->brief,
                'day' => $draft->plan_day,
                'previous_topic' => $draft->topic,
                'previous_caption' => $draft->content['caption'],
                'other_topics' => $plan->drafts()->where('id', '!=', $draft->id)->pluck('topic')->all(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            [$replacement] = $generator->generate($settings, $company->name, $plan->brand, $brief, true, plan: true, revision: true);
            $draft->fill($replacement)->forceFill([
                'review_revision' => $this->revision + 1,
                'review_status' => 'pending',
                'discord_review_message_id' => null,
            ]);
            $draft->image_path = $images->storeGraphic($company, $plan, $draft);
            $discord->sendDraft($plan, $draft, $settings->discord_token);
        });
    }

    public function failed(?Throwable $error): void
    {
        app(Tenant::class)->use($this->companyId, function (): void {
            MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'retrying')
                ->where('review_revision', $this->revision)->update(['review_status' => $this->previousStatus]);
        });
    }
}
