<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Jobs\BuildMarketingPlan;
use App\Domain\Marketing\Jobs\ReviseMarketingDraft;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingContact;
use App\Domain\Marketing\Services\MarketingDiscord;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Marketing\Services\MarketingGenerator;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class MarketingPlanController extends ApiController
{
    public function index(Tenant $tenant, MarketingGenerator $generator, MarketingImages $images, MarketingFacebook $facebook): JsonResponse
    {
        $settings = AssistantSetting::query()->first();
        $publishing = $facebook->configurationFor($tenant->id());
        $profile = MarketingProfile::query()->first();

        return $this->payload([
            'contact' => MarketingContact::forCompany($tenant->company()),
            'channel_id' => $profile?->discord_channel_id,
            'brand_saved' => filled($profile?->brand),
            'text_configured' => $generator->configured($settings),
            'renderer_available' => $images->available(),
            'discord_configured' => filled($settings?->readableCredential('discord_token')),
            'publishing' => $this->publishingPayload($publishing, $facebook),
            'unattributed_leads' => MarketingLead::query()->whereNull('marketing_draft_id')->count(),
            'plans' => MarketingPlan::query()->latest()->latest('id')->limit(10)->get(),
        ]);
    }

    public function updatePublishing(Request $request, Tenant $tenant, MarketingFacebook $facebook): JsonResponse
    {
        $input = $request->validate([
            'page_id' => ['required', 'string', 'regex:/\A[0-9]{5,20}\z/'],
            'reviewer_id' => ['required', 'string', 'regex:/\A[0-9]{17,20}\z/'],
            'page_access_token' => ['nullable', 'string', 'max:2048', 'regex:/\A[\x21-\x7e]+\z/'],
            'publish_time' => ['nullable', 'string', 'regex:/\A(?:0[0-9]|1[01]):[0-5][0-9]\z/'],
            'second_publish_time' => ['sometimes', 'nullable', 'string', 'regex:/\A(?:1[2-9]|2[0-3]):[0-5][0-9]\z/'],
        ]);
        $profile = MarketingProfile::query()->first();
        abort_if($profile === null, 422, 'Save the brand profile before setting up Facebook publishing.');
        $current = $facebook->configurationFor($tenant->id());
        $token = $input['page_access_token'] ?? $current['token'];
        if (blank($token)) {
            throw ValidationException::withMessages(['page_access_token' => 'Enter the access token for the Facebook test Page.']);
        }

        if ($input['page_id'] !== $current['page_id'] || isset($input['page_access_token']) || $profile->facebook_test_page_id === null) {
            if (! $facebook->matchesPage($input['page_id'], $token)) {
                throw ValidationException::withMessages(['page_access_token' => 'Facebook could not verify that this token belongs to the test Page.']);
            }
        }

        $profile->update([
            'facebook_test_page_id' => $input['page_id'],
            'facebook_test_page_token' => $token,
            'discord_reviewer_id' => $input['reviewer_id'],
            'publish_time' => $input['publish_time'] ?? $current['publish_time'],
            'second_publish_time' => array_key_exists('second_publish_time', $input)
                ? $input['second_publish_time'] : $current['second_publish_time'],
        ]);

        return $this->payload($this->publishingPayload($facebook->configurationFor($tenant->id()), $facebook));
    }

    private function publishingPayload(array $settings, MarketingFacebook $facebook): array
    {
        return [
            'page_id' => $settings['page_id'],
            'reviewer_id' => $settings['reviewer_id'],
            'publish_time' => $settings['publish_time'],
            'second_publish_time' => $settings['second_publish_time'],
            'has_token' => filled($settings['token']),
            'token_needs_replacement' => $settings['token_needs_replacement'],
            'enabled' => $facebook->enabled($settings),
        ];
    }

    public function channel(Request $request): JsonResponse
    {
        $input = $request->validate(['channel_id' => ['required', 'string', 'regex:/\A[0-9]{17,20}\z/']]);
        $profile = MarketingProfile::query()->first();
        abort_if($profile === null, 422, 'Save the brand profile before setting the Discord channel.');
        $profile->update(['discord_channel_id' => $input['channel_id']]);

        return $this->payload(['channel_id' => $profile->discord_channel_id]);
    }

    public function store(Request $request, Tenant $tenant, MarketingGenerator $generator, MarketingImages $images, MarketingFacebook $facebook): JsonResponse
    {
        $input = $request->validate([
            'brief' => ['nullable', 'string', 'max:500'],
            'daily_topics' => ['nullable', 'array', 'list', 'size:'.MarketingPlan::DAYS],
            'daily_topics.*' => ['nullable', 'string', 'max:250', 'distinct:ignore_case'],
            'include_afternoon' => ['sometimes', 'boolean'],
            'afternoon_topics' => ['nullable', 'array', 'list', 'size:'.MarketingPlan::DAYS],
            'afternoon_topics.*' => ['nullable', 'string', 'max:250', 'distinct:ignore_case'],
        ]);
        $settings = AssistantSetting::query()->first();
        if (! $generator->configured($settings)) {
            throw ValidationException::withMessages(['generation' => 'Configure a text AI provider in Marketing Publishing settings to generate the plan.']);
        }
        abort_unless($images->available(), 503, 'Install Poppler on the queue worker to render marketing graphics.');
        $publishing = $facebook->configurationFor($tenant->id());
        $page = $facebook->enabled($publishing) ? $publishing['page_id'] : null;
        $time = $publishing['publish_time'];
        abort_if($page !== null && ! preg_match('/\A(?:0[0-9]|1[0-1]):[0-5][0-9]\z/', $time), 422, 'Set a morning publishing time in HH:MM format.');

        $includeAfternoon = $request->boolean('include_afternoon',
            $publishing['second_publish_time'] !== null || filled($input['afternoon_topics'] ?? null));
        $secondTime = $publishing['second_publish_time'] ?? '15:00';
        $start = CarbonImmutable::tomorrow('Asia/Manila');
        $plan = DB::transaction(function () use ($input, $settings, $page, $time, $secondTime, $start, $includeAfternoon): MarketingPlan {
            $profile = MarketingProfile::query()->lockForUpdate()->first();
            abort_if($profile === null, 422, 'Save your brand profile first.');
            abort_if(blank($profile->discord_channel_id) || blank($settings->discord_token), 422, 'Save the Marketing channel ID and connect your Discord bot first.');
            abort_if(MarketingPlan::query()->whereIn('status', ['queued', 'generating'])->exists(), 409, 'A five-day plan is already being generated.');

            return MarketingPlan::query()->create([
                'brief' => $input['brief'] ?? null,
                'daily_topics' => $input['daily_topics'] ?? null,
                'include_afternoon' => $includeAfternoon,
                'afternoon_topics' => $includeAfternoon ? ($input['afternoon_topics'] ?? null) : null,
                'brand' => $profile->brand,
                'discord_channel_id' => $profile->discord_channel_id,
                'facebook_page_id' => $page,
                'first_publish_at' => $page === null ? null : $start->setTimeFromTimeString($time)->utc(),
                'second_publish_at' => $page === null || ! $includeAfternoon ? null
                    : $start->setTimeFromTimeString($secondTime)->utc(),
            ]);
        });

        return $this->queue($plan, $tenant);
    }

    public function checkDiscord(MarketingDiscord $discord): JsonResponse
    {
        $channel = MarketingProfile::query()->value('discord_channel_id');
        $token = AssistantSetting::query()->first()?->discord_token;
        abort_if(blank($channel), 422, 'Save the Marketing channel ID first.');
        abort_if(blank($token), 422, 'Save the Discord bot token in Marketing Publishing settings first.');
        $discord->checkChannel($channel, $token);

        return $this->payload(['accessible' => true]);
    }

    public function show(MarketingPlan $plan): JsonResponse
    {
        return $this->payload($plan->load(['drafts' => fn ($drafts) => $drafts->withCount([
            'leads as website_leads_count' => fn ($leads) => $leads->where('channel', 'website'),
            'leads as messenger_leads_count' => fn ($leads) => $leads->where('channel', 'messenger'),
        ])])->toArray());
    }

    public function restart(MarketingPlan $plan, Tenant $tenant, MarketingGenerator $generator, MarketingImages $images): JsonResponse
    {
        $settings = AssistantSetting::query()->first();
        abort_if(! $plan->drafts()->exists() && ! $generator->configured($settings), 422, 'Configure a text AI provider in Marketing Publishing settings first.');
        abort_unless($images->available(), 503, 'Install Poppler on the queue worker to render marketing graphics.');

        DB::transaction(function () use ($plan): void {
            $profile = MarketingProfile::query()->lockForUpdate()->first();
            abort_if(blank($profile?->discord_channel_id), 422, 'Save the Marketing Discord channel first.');
            abort_if(MarketingPlan::query()->whereIn('status', ['queued', 'generating'])->exists(), 409, 'A five-day plan is already being generated.');
            abort_unless(MarketingPlan::query()->whereKey($plan->id)->where('status', 'failed')->update([
                'status' => 'queued', 'discord_status' => 'pending', 'failure_reason' => null,
                'discord_channel_id' => $profile->discord_channel_id,
            ]), 409, 'Only a failed plan can be restarted.');
        });

        return $this->queue($plan, $tenant);
    }

    private function queue(MarketingPlan $plan, Tenant $tenant): JsonResponse
    {
        try {
            BuildMarketingPlan::dispatch($tenant->id(), $plan->id);
        } catch (Throwable $error) {
            MarketingPlan::query()->whereKey($plan->id)->where('status', 'queued')
                ->update(['status' => 'failed', 'failure_reason' => 'The plan could not be added to the queue.']);
            throw $error;
        }

        return $this->payload($plan->refresh()->load('drafts')->toArray())->setStatusCode(202);
    }

    public function approve(Request $request, MarketingPlan $plan): JsonResponse
    {
        $input = $request->validate([
            'draft_ids' => ['required', 'array', 'list', 'min:2', 'max:3'],
            'draft_ids.*' => ['required', 'ulid', 'distinct:strict'],
        ]);
        $approved = DB::transaction(function () use ($plan, $input): MarketingPlan {
            $current = MarketingPlan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_if($current->facebook_page_id !== null, 409, 'Review each scheduled post in Discord.');
            abort_unless($current->status === 'ready', 409, 'Wait for all five images before approving a plan.');
            $drafts = $current->drafts()->whereKey($input['draft_ids'])->whereNotNull('image_path')->pluck('id')->all();
            if (count($drafts) !== count($input['draft_ids'])) {
                throw ValidationException::withMessages(['draft_ids' => 'Choose posts with images from this plan.']);
            }
            if ($current->approved_at !== null) {
                abort_unless($current->approved_ids === $drafts, 409, 'This plan has already been approved.');
            } else {
                $current->update(['approved_ids' => $drafts, 'approved_at' => now()]);
            }

            return $current->load('drafts');
        });

        return $this->payload($approved->toArray());
    }

    public function retryDiscord(MarketingPlan $plan, Tenant $tenant): JsonResponse
    {
        $channel = MarketingProfile::query()->value('discord_channel_id');
        abort_if(blank($channel) || blank(AssistantSetting::query()->first()?->discord_token), 422, 'Check the Marketing Discord settings.');
        abort_if($plan->first_publish_at !== null && $channel !== $plan->discord_channel_id, 409,
            'Restore this plan’s original Discord review channel before retrying delivery.');
        abort_unless(MarketingPlan::query()->whereKey($plan->id)->where('status', 'ready')
            ->where('discord_status', 'failed')->update(['discord_status' => 'pending', 'discord_channel_id' => $channel]),
            409, 'This plan is not eligible for a Discord retry.');

        try {
            BuildMarketingPlan::dispatch($tenant->id(), $plan->id, BuildMarketingPlan::SEND);
        } catch (Throwable $error) {
            MarketingPlan::query()->whereKey($plan->id)->where('discord_status', 'pending')->update(['discord_status' => 'failed']);
            throw $error;
        }

        return $this->payload($plan->refresh()->load('drafts')->toArray())->setStatusCode(202);
    }

    public function retryReplacement(MarketingDraft $draft): JsonResponse
    {
        abort_unless(MarketingDraft::query()->whereKey($draft->id)->whereNotNull('replaces_draft_id')
            ->where('review_status', 'replacement_failed')->where('publish_at', '>', now())
            ->update(['review_status' => 'replacement_queued']), 409,
            'Only a failed replacement with a future scheduled slot can be retried.');

        try {
            ReviseMarketingDraft::dispatch($draft->company_id, $draft->id, $draft->review_revision, 'replacement_queued');
        } catch (Throwable $error) {
            report($error);
        }

        return $this->payload($draft->plan->load('drafts')->toArray())->setStatusCode(202);
    }
}
