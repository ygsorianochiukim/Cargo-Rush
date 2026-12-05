<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncMarketingInsights implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $companyId, public readonly string $draftId) {}

    public function uniqueId(): string
    {
        return $this->draftId;
    }

    public function handle(Tenant $tenant, MarketingFacebook $facebook): void
    {
        $tenant->use($this->companyId, function () use ($facebook): void {
            $draft = MarketingDraft::query()->with('plan')->where('review_status', 'published')
                ->whereNotNull('facebook_post_id')->find($this->draftId);
            if ($draft !== null) {
                $draft->forceFill([
                    'insights_checked_at' => now(),
                    ...$facebook->insights($draft),
                ])->saveOrFail();
            }
        });
    }
}
