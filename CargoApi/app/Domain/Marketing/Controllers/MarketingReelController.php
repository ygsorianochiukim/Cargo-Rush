<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Jobs\PublishMarketingReel;
use App\Domain\Marketing\Jobs\RenderMarketingReel;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Models\MarketingReel;
use App\Domain\Marketing\Services\MarketingBrand;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Marketing\Services\MarketingGenerator;
use App\Domain\Marketing\Services\MarketingReelGenerator;
use App\Domain\Marketing\Services\MarketingReelVideo;
use App\Domain\Marketing\Services\PhilippinesTrends;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\File;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class MarketingReelController extends ApiController
{
    public function index(Tenant $tenant, MarketingGenerator $generator, MarketingReelVideo $video, MarketingFacebook $facebook): JsonResponse
    {
        abort_unless($company = $tenant->company(), 403);
        $page = $facebook->configurationFor($company->id);

        return $this->payload([
            'ai_configured' => $generator->configured(AssistantSetting::query()->first()),
            'renderer_available' => $video->available(),
            'facebook_page_id' => $facebook->pageConfigured($page) ? $page['page_id'] : null,
            'reels' => MarketingReel::query()->latest('updated_at')->latest('id')->paginate(12),
        ]);
    }

    public function store(Request $request, Tenant $tenant, MarketingGenerator $generator, MarketingReelGenerator $reelGenerator, PhilippinesTrends $trends): JsonResponse
    {
        abort_unless($company = $tenant->company(), 403);
        $input = $request->validate([
            'brief' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'url:http,https', 'max:500'],
            'use_trends' => ['sometimes', 'boolean'],
            'photos' => ['sometimes', 'array', 'list', 'max:5'],
            'photos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072', 'dimensions:max_width=3000,max_height=3000'],
        ]);
        $useTrends = $input['use_trends'] ?? false;
        if (! $useTrends && blank($input['brief'] ?? null)) {
            throw ValidationException::withMessages(['brief' => 'Enter a brief or include trend research.']);
        }

        $settings = AssistantSetting::query()->first();
        if ($settings === null || ! $generator->configured($settings)) {
            throw ValidationException::withMessages(['generation' => 'Save an AI provider and API key in Marketing Publishing settings first.']);
        }
        $sources = $useTrends ? $trends->current(includeLogistics: true) : [];
        if ($sources === [] && blank($input['brief'] ?? null)) {
            throw ValidationException::withMessages(['brief' => 'Trend research is unavailable. Enter a brief to continue.']);
        }
        $lessons = MarketingReel::query()->whereNotNull('review')->latest('updated_at')->limit(3)
            ->get(['review'])->pluck('review.lesson')->all();
        $ideas = $reelGenerator->ideas($settings, [
            ...$this->brand($company->name), 'brief' => $input['brief'] ?? null,
            'research' => $sources, 'prior_lessons' => $lessons,
        ]);
        if (isset($input['source_url'])) {
            $sources[] = ['topic' => 'Brief reference', 'source' => 'Provided link', 'url' => $input['source_url']];
        }

        $photos = $input['photos'] ?? [];
        $reel = new MarketingReel([
            ...$ideas, 'brief' => $input['brief'] ?? null, 'sources' => $sources,
            'photos' => array_map(fn ($photo): string => Str::limit($photo->getClientOriginalName(), 120, ''), $photos),
        ]);
        try {
            DB::transaction(function () use ($reel, $photos): void {
                $reel->saveOrFail();
                foreach ($photos as $index => $photo) {
                    abort_unless($photo->storeAs($reel->photoDirectory(), 'photo-'.($index + 1), 'local'), 503, 'A sample picture could not be saved.');
                }
            });
        } catch (Throwable $error) {
            if ($photos !== [] && $reel->getKey() !== null) {
                Storage::disk('local')->deleteDirectory($reel->photoDirectory());
            }

            throw $error;
        }

        return $this->payload($reel->refresh()->toArray())->setStatusCode(201);
    }

    public function show(Tenant $tenant, string $reel): JsonResponse
    {
        return $this->payload($this->find($tenant, $reel)->toArray());
    }

    public function selectIdea(Request $request, Tenant $tenant, string $reel, MarketingReelGenerator $generator): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['ideas']);
        $input = $request->validate([
            'idea_index' => ['required', 'integer', 'between:0,5'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        $this->requireRevision($reel, (int) $input['revision']);
        $idea = $reel->ideas[$input['idea_index']];
        $script = $generator->scenes(AssistantSetting::query()->first(), $reel, [
            ...$this->brand($tenant->company()->name), 'idea' => $idea, 'brief' => $reel->brief,
            'research' => array_values(array_filter($reel->sources, fn (array $source): bool => $source['source'] !== 'Provided link')),
        ]);

        return $this->payload($this->transition($reel, [...$script, 'idea_index' => $input['idea_index'], 'status' => 'script'])->toArray());
    }

    public function approveScript(Request $request, Tenant $tenant, string $reel): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['script', 'script_approved', 'preview', 'render_failed', 'approved']);
        $input = $request->validate([...$reel->sceneRules(), 'revision' => ['required', 'integer', 'min:0']]);
        $this->requireRevision($reel, (int) $input['revision']);
        $previousRender = $reel->render_id;
        $this->transition($reel, [
            'scenes' => $input['scenes'], 'status' => 'script_approved', 'render_id' => null, 'failure_reason' => null,
        ]);
        $this->removeRender($reel, $previousRender);

        return $this->payload($reel->toArray());
    }

    public function render(Request $request, Tenant $tenant, string $reel, MarketingReelVideo $video): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['script_approved', 'preview', 'render_failed', 'approved']);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'music' => ['sometimes', 'boolean'],
            'narration' => ['sometimes', 'array', 'list', 'size:'.count($reel->scenes)],
            'narration.*' => ['required', 'file', 'max:5120', 'mimes:mp3,m4a,aac,wav,ogg,webm,flac,mp4'],
        ]);
        $this->requireRevision($reel, (int) $input['revision']);
        abort_unless($video->available(), 503, 'Install FFmpeg and enable PHP GD with FreeType to render reels.');
        $renderId = (string) Str::ulid();
        $directory = $reel->renderDirectory($renderId);
        $previousRender = $reel->render_id;

        try {
            foreach ($input['narration'] ?? [] as $index => $file) {
                abort_unless($file->storeAs($directory, "voice-{$index}.audio", 'local'), 503, 'The recording could not be saved.');
            }
            if ($input['music'] ?? false) {
                $track = resource_path('marketing/audio/studio-instrumental.mp3');
                abort_unless(is_readable($track) && Storage::disk('local')->putFileAs($directory, new File($track), MarketingReelVideo::MUSIC_FILE),
                    503, 'The background music could not be added.');
            }
            $this->transition($reel, ['status' => 'queued', 'render_id' => $renderId, 'failure_reason' => null]);
        } catch (Throwable $error) {
            $this->removeRender($reel, $renderId);

            throw $error;
        }

        try {
            RenderMarketingReel::dispatch($reel->company_id, $reel->id, $renderId);
        } catch (Throwable $error) {
            MarketingReel::query()->whereKey($reel->id)->where('render_id', $renderId)->where('status', 'queued')
                ->update(['status' => 'render_failed', 'failure_reason' => 'The render could not be queued. Try again.']);
            report($error);
        }
        $this->removeRender($reel, $previousRender);

        return $this->payload($reel->refresh()->toArray())->setStatusCode(202);
    }

    public function approveVideo(Request $request, Tenant $tenant, string $reel): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['preview']);
        $this->requireRevision($reel, (int) $request->validate(['revision' => ['required', 'integer', 'min:0']])['revision']);
        $this->videoPath($reel);

        return $this->payload($this->transition($reel, ['status' => 'approved'])->toArray());
    }

    public function video(Tenant $tenant, string $reel): BinaryFileResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['preview', 'approved', 'published', ...MarketingReel::FACEBOOK_IN_PROGRESS]);

        return response()->file($this->videoPath($reel), $this->videoHeaders());
    }

    public function download(Tenant $tenant, string $reel): BinaryFileResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['approved', 'published', ...MarketingReel::FACEBOOK_IN_PROGRESS]);

        return response()->download($this->videoPath($reel), 'cargo-reel-'.$reel->id.'.mp4', $this->videoHeaders());
    }

    public function publish(Request $request, Tenant $tenant, string $reel): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['approved']);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'published_url' => ['nullable', 'url:http,https', 'max:500'],
        ]);
        $this->requireRevision($reel, (int) $input['revision']);

        return $this->payload($this->transition($reel, [
            'status' => 'published', 'published_at' => now(), 'published_url' => $input['published_url'] ?? null,
            'failure_reason' => null,
        ])->toArray());
    }

    public function publishFacebook(Request $request, Tenant $tenant, string $reel, MarketingFacebook $facebook): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['approved']);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'page_id' => ['required', 'string', 'regex:/\A[0-9]{5,20}\z/'],
            'caption' => ['nullable', 'string', 'max:2200'],
        ]);
        $this->requireRevision($reel, (int) $input['revision']);
        $settings = $facebook->configurationFor($reel->company_id);
        abort_unless($facebook->pageConfigured($settings), 422, 'Connect a Facebook Page in Publishing settings first.');
        abort_unless($settings['page_id'] === $input['page_id'], 409, 'The connected Facebook Page changed. Reload Reel Studio and try again.');
        $this->videoPath($reel);

        $this->transition($reel, [
            'status' => 'facebook_queued', 'facebook_page_id' => $settings['page_id'],
            'facebook_video_id' => null, 'failure_reason' => null,
        ]);
        try {
            PublishMarketingReel::dispatch($reel->company_id, $reel->id, $reel->revision, $input['caption'] ?? null);
        } catch (Throwable $error) {
            MarketingReel::query()->whereKey($reel->id)->where('revision', $reel->revision)->where('status', 'facebook_queued')
                ->update(['status' => 'approved', 'facebook_page_id' => null, 'failure_reason' => 'The Facebook post could not be queued. Try again.']);
            report($error);
        }

        return $this->payload($reel->refresh()->toArray())->setStatusCode(202);
    }

    public function checkFacebook(Request $request, Tenant $tenant, string $reel, MarketingFacebook $facebook): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['facebook_processing']);
        $this->requireRevision($reel, (int) $request->validate(['revision' => ['required', 'integer', 'min:0']])['revision']);
        $settings = $facebook->configurationFor($reel->company_id);
        abort_unless($facebook->pageConfigured($settings) && $settings['page_id'] === $reel->facebook_page_id,
            422, 'Reconnect the Facebook Page used for this reel to check its status.');
        $status = $facebook->reelStatus($settings['token'], $reel->facebook_video_id);
        abort_if($status === null, 502, 'Facebook could not confirm this reel’s status. Check the Page token and try again.');

        $changes = match ($status) {
            'published' => [
                'status' => 'published', 'published_at' => now(), 'failure_reason' => null,
                'published_url' => 'https://www.facebook.com/reel/'.$reel->facebook_video_id,
            ],
            'failed' => [
                'status' => 'approved', 'facebook_page_id' => null, 'facebook_video_id' => null,
                'failure_reason' => 'Facebook reported that the reel could not be published. You can try again.',
            ],
            default => [],
        };

        return $this->payload(($changes === [] ? $reel : $this->transition($reel, $changes))->toArray());
    }

    public function review(Request $request, Tenant $tenant, string $reel): JsonResponse
    {
        $reel = $this->find($tenant, $reel);
        $this->requireStatus($reel, ['published']);
        abort_if($reel->published_at->addDays(7)->isFuture(), 409, 'The seven-day review opens one week after publication.');
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'views' => ['required', 'integer', 'between:0,2147483647'],
            'shares' => ['nullable', 'integer', 'between:0,2147483647'],
            'retention' => ['nullable', 'numeric', 'between:0,100'],
            'lesson' => ['required', 'string', 'max:500'],
        ]);
        $this->requireRevision($reel, (int) $input['revision']);
        unset($input['revision']);

        return $this->payload($this->transition($reel, ['review' => $input])->toArray());
    }

    private function find(Tenant $tenant, string $id): MarketingReel
    {
        abort_unless($tenant->company(), 403);

        return MarketingReel::query()->findOrFail($id);
    }

    private function requireStatus(MarketingReel $reel, array $statuses): void
    {
        abort_unless(in_array($reel->status, $statuses, true), 409, 'This action is unavailable at the current stage.');
    }

    private function requireRevision(MarketingReel $reel, int $revision): void
    {
        abort_unless($reel->revision === $revision, 409, 'The reel changed. Refresh it and try again.');
    }

    private function transition(MarketingReel $reel, array $changes): MarketingReel
    {
        // Use the model casts before the compare-and-swap update.
        $reel->forceFill([...$changes, 'revision' => $reel->revision + 1]);
        $updated = MarketingReel::query()->whereKey($reel->id)->where('revision', $reel->getOriginal('revision'))
            ->where('status', $reel->getOriginal('status'))->update($reel->getDirty());
        abort_unless($updated, 409, 'The reel changed. Refresh it and try again.');

        return $reel->refresh();
    }

    private function brand(string $company): array
    {
        $cargoRush = MarketingBrand::appliesTo($company);

        return [
            'company' => $cargoRush ? MarketingBrand::NAME : $company,
            'brand' => MarketingProfile::query()->first()?->brand,
            'official_brand_guide' => $cargoRush ? MarketingBrand::generationGuide() : null,
        ];
    }

    private function videoPath(MarketingReel $reel): string
    {
        $disk = Storage::disk('local');
        $file = $reel->videoFile();
        abort_unless($file !== null && $disk->exists($file), 404, 'The rendered video is unavailable.');

        return $disk->path($file);
    }

    private function videoHeaders(): array
    {
        return ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store'];
    }

    private function removeRender(MarketingReel $reel, ?string $renderId): void
    {
        if ($renderId !== null) {
            Storage::disk('local')->deleteDirectory($reel->renderDirectory($renderId));
        }
    }
}
