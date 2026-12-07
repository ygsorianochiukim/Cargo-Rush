<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Marketing\Models\MarketingReel;
use App\Domain\Marketing\Services\MarketingReelVideo;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RenderMarketingReel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $companyId,
        public readonly string $reelId,
        public readonly string $renderId,
    ) {}

    public function handle(Tenant $tenant, MarketingReelVideo $video): void
    {
        $tenant->use($this->companyId, function () use ($tenant, $video): void {
            $reel = $this->query()->where('status', 'queued')->first();
            $company = $tenant->company();
            if ($reel === null || $company === null || ! $this->query()->where('status', 'queued')->update(['status' => 'rendering'])) {
                return;
            }

            $video->render($reel, $company->name, $this->renderId);
            $this->query()->where('status', 'rendering')->update(['status' => 'preview']);
        });
    }

    public function failed(?Throwable $error): void
    {
        app(Tenant::class)->use($this->companyId, function () use ($error): void {
            $reel = $this->query()->whereIn('status', ['queued', 'rendering'])->first();
            if ($reel === null) {
                return;
            }
            $message = $error?->getMessage() === MarketingReelVideo::INVALID_NARRATION
                ? $error->getMessage()
                : 'Rendering stopped. Check the narration format and the render worker before trying again.';
            Storage::disk('local')->deleteDirectory($reel->renderDirectory($this->renderId));
            $this->query()->whereIn('status', ['queued', 'rendering'])->update([
                'status' => 'render_failed',
                'failure_reason' => $message,
            ]);
        });
    }

    private function query(): Builder
    {
        return MarketingReel::query()->whereKey($this->reelId)->where('render_id', $this->renderId);
    }
}
