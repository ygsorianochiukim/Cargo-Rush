<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishMarketingDraft implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public int $uniqueFor = 600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $companyId, public readonly string $draftId) {}

    public function uniqueId(): string
    {
        return $this->draftId;
    }

    public function handle(Tenant $tenant, MarketingFacebook $facebook, MarketingImages $images): void
    {
        $tenant->use($this->companyId, function () use ($facebook, $images, $tenant): void {
            if (! MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'scheduled')
                ->where('publish_at', '<=', now())->update(['review_status' => 'publishing'])) {
                return;
            }

            $draft = MarketingDraft::query()->with('plan')->findOrFail($this->draftId);
            if (! $draft->publish_at->setTimezone('Asia/Manila')->isSameDay(now('Asia/Manila'))) {
                $draft->update(['review_status' => 'missed']);

                return;
            }
            if ($draft->plan !== null && ($company = $tenant->company()) !== null) {
                $images->ensureCurrentBranding($company, $draft->plan, $draft);
            }
            $id = $facebook->publish($draft);
            $replacement = DB::transaction(function () use ($draft, $id): ?MarketingDraft {
                $day = $draft->plan_day;
                $postedNow = $draft->original_publish_at !== null;
                $draft->forceFill([
                    'review_status' => 'published',
                    'facebook_post_id' => $id,
                    'published_at' => now(),
                    ...($postedNow ? ['plan_day' => null, 'posted_now_day' => $day] : []),
                ])->saveOrFail();

                if (! $postedNow || $day === null || $draft->original_publish_at->lte(now())) {
                    return null;
                }
                $replacement = $draft->plan->drafts()->make([
                    'plan_day' => $day,
                    'publish_at' => $draft->original_publish_at,
                    'review_status' => 'replacement_queued',
                    'topic' => $draft->topic,
                    'content' => $draft->content,
                ]);
                $replacement->forceFill(['replaces_draft_id' => $draft->id, 'review_revision' => 1])->saveOrFail();

                return $replacement;
            });

            if ($replacement !== null) {
                try {
                    ReviseMarketingDraft::dispatch($replacement->company_id, $replacement->id, $replacement->review_revision, 'replacement_queued');
                } catch (Throwable $error) {
                    // The scheduler retries dispatch of queued replacements.
                    report($error);
                }
            }
        });
    }

    public function failed(?Throwable $error): void
    {
        // A timed-out POST may have succeeded. Leave it for review to avoid reposting it.
        app(Tenant::class)->use($this->companyId, function (): void {
            MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'publishing')
                ->update(['review_status' => 'publish_failed']);
        });
        Log::warning('Scheduled Facebook post could not be confirmed.', ['draft_id' => $this->draftId]);
    }
}
