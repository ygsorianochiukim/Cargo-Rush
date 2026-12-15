<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Marketing\Models\MarketingReel;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PublishMarketingReel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public bool $failOnTimeout = true;

    private const UNCONFIRMED = 'Facebook did not confirm the publish request. Check its status before posting again.';

    public function __construct(
        public readonly string $companyId,
        public readonly string $reelId,
        public readonly int $revision,
        public readonly ?string $caption,
    ) {}

    public function handle(Tenant $tenant, MarketingFacebook $facebook): void
    {
        $tenant->use($this->companyId, function () use ($facebook): void {
            if (! $this->query()->where('status', 'facebook_queued')->update(['status' => 'facebook_uploading'])) {
                return;
            }

            $attempt = $this->query()->where('status', 'facebook_uploading');
            $reel = $attempt->firstOrFail();
            $settings = $facebook->configurationFor($this->companyId);
            $disk = Storage::disk('local');
            $videoFile = $reel->videoFile();
            if (! $facebook->pageConfigured($settings) || $settings['page_id'] !== $reel->facebook_page_id
                || ! $facebook->matchesPage($settings['page_id'], $settings['token'])) {
                $attempt->update($this->retryableFailure('Check the connected Facebook Page and token in Publishing settings.'));

                return;
            }
            if ($videoFile === null || ! $disk->exists($videoFile)) {
                $attempt->update($this->retryableFailure('The approved MP4 is unavailable.'));

                return;
            }

            try {
                $video = $facebook->uploadReel($settings['page_id'], $settings['token'], $disk->path($videoFile));
            } catch (RuntimeException $error) {
                $attempt->update($this->retryableFailure($error->getMessage()));

                return;
            }

            // Save the video ID before the only request that can publish it.
            if (! $attempt->update(['facebook_video_id' => $video])) {
                return;
            }
            $title = $reel->ideas[$reel->idea_index]['topic'] ?? 'Cargo Rush reel';
            $accepted = $facebook->finishReel($settings['page_id'], $settings['token'], $video, $title, $this->caption);
            $attempt->update($accepted === false
                ? $this->retryableFailure('Facebook rejected the publish request. Check the Page token, publishing permissions, and video.')
                : ['status' => 'facebook_processing', 'failure_reason' => $accepted === null ? self::UNCONFIRMED : null]);
        });
    }

    public function failed(?Throwable $error): void
    {
        app(Tenant::class)->use($this->companyId, function (): void {
            $query = $this->query()->whereIn('status', ['facebook_queued', 'facebook_uploading']);
            (clone $query)->whereNull('facebook_video_id')
                ->update($this->retryableFailure('The Facebook upload stopped. Try posting the reel again.'));
            $query->whereNotNull('facebook_video_id')->update([
                'status' => 'facebook_processing', 'failure_reason' => self::UNCONFIRMED,
            ]);
        });
    }

    private function retryableFailure(string $message): array
    {
        return [
            'status' => 'approved', 'facebook_page_id' => null, 'facebook_video_id' => null,
            'failure_reason' => $message,
        ];
    }

    private function query(): Builder
    {
        return MarketingReel::query()->whereKey($this->reelId)->where('revision', $this->revision);
    }
}
