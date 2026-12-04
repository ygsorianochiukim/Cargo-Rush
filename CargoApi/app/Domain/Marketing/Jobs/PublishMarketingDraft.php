<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishMarketingDraft implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $companyId, public readonly string $draftId) {}

    public function uniqueId(): string
    {
        return $this->draftId;
    }

    public function handle(Tenant $tenant, MarketingFacebook $facebook): void
    {
        $tenant->use($this->companyId, function () use ($facebook): void {
            if (! MarketingDraft::query()->whereKey($this->draftId)->where('review_status', 'scheduled')
                ->where('publish_at', '<=', now())->update(['review_status' => 'publishing'])) {
                return;
            }

            $draft = MarketingDraft::query()->with('plan')->findOrFail($this->draftId);
            if (! $draft->publish_at->setTimezone('Asia/Manila')->isSameDay(now('Asia/Manila'))) {
                $draft->update(['review_status' => 'missed']);

                return;
            }
            $id = $facebook->publish($draft);
            $draft->forceFill(['review_status' => 'published', 'facebook_post_id' => $id])->saveOrFail();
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
