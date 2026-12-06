<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Marketing\Jobs\PublishMarketingDraft;
use App\Domain\Marketing\Jobs\ReviseMarketingDraft;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class MarketingDiscordReviewController extends ApiController
{
    public function __invoke(Request $request, string $draft, AssistantService $assistant, MarketingFacebook $facebook): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $assistant->isBotToken($token), 403);
        $idRule = ['required', 'string', 'regex:/\A[0-9]{17,20}\z/'];
        $input = $request->validate([
            'reviewer_id' => $idRule,
            'channel_id' => $idRule,
            'message_id' => $idRule,
            'revision' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:confirm,post_now,reject,retry'],
        ]);
        $settings = $facebook->configurationFor($request->user()->company_id);
        abort_unless($input['reviewer_id'] === $settings['reviewer_id']
            && $input['channel_id'] === MarketingProfile::query()->value('discord_channel_id'), 403);

        $review = DB::transaction(function () use ($draft, $input, $facebook, $settings): array|JsonResponse {
            $post = MarketingDraft::query()->with('plan')->lockForUpdate()->findOrFail($draft);
            abort_unless($facebook->enabled($settings), 409, 'Set up Facebook publishing in Marketing before reviewing this post.');
            abort_unless($post->plan?->facebook_page_id === $settings['page_id'], 409,
                'This plan belongs to a different Facebook Page. Create a new plan for the Page currently selected in Marketing.');
            abort_unless($post->plan->discord_channel_id === $input['channel_id'], 409,
                'This plan belongs to a different Discord channel. Create a new plan for the channel currently selected in Marketing.');
            abort_unless($post->plan->status === 'ready' && $post->publish_at !== null && $post->image_path !== null,
                409, 'This post is not ready for review. Check the plan in Marketing.');
            $previous = $post->review_status;
            if ($post->discord_review_message_id !== $input['message_id'] || $post->review_revision !== (int) $input['revision']) {
                $latest = in_array($previous, ['pending', 'rejected'], true) ? $post->discord_review_message_id : null;

                return response()->json([
                    'message' => $latest === null ? 'This review is no longer current. Check the plan in Marketing for its status.' : 'Open the latest review for this day.',
                    'latest_review_message_id' => $latest,
                ], 409);
            }
            abort_unless($previous === 'pending' || ($previous === 'rejected' && $input['action'] === 'retry'),
                409, 'This post has already been reviewed or is being regenerated.');
            abort_if(in_array($input['action'], ['confirm', 'retry'], true) && $post->publish_at->lte(now()), 409, 'The scheduled time for this day has passed.');
            $post->forceFill([
                'review_status' => match ($input['action']) {
                    'confirm', 'post_now' => 'scheduled',
                    'reject' => 'rejected',
                    'retry' => 'retrying',
                },
                ...($input['action'] === 'post_now' ? [
                    'original_publish_at' => $post->publish_at,
                    'publish_at' => now(),
                ] : []),
            ])->saveOrFail();

            return [$post, $previous];
        });
        if ($review instanceof JsonResponse) {
            return $review;
        }
        [$post, $previous] = $review;

        if ($input['action'] === 'post_now') {
            try {
                PublishMarketingDraft::dispatch($post->company_id, $post->id);
            } catch (Throwable $error) {
                // The scheduler can pick up a due post if dispatch is temporarily unavailable.
                report($error);
            }

            $post->refresh();
        } elseif ($post->review_status === 'retrying') {
            try {
                ReviseMarketingDraft::dispatch($post->company_id, $post->id, $post->review_revision, $previous);
            } catch (Throwable $error) {
                MarketingDraft::query()->whereKey($post->id)->where('review_status', 'retrying')->update(['review_status' => $previous]);
                throw $error;
            }
        }

        return $this->payload([
            'status' => $post->review_status,
            'replacement_planned' => $input['action'] === 'post_now'
                && $post->original_publish_at?->gt(now()) === true,
        ]);
    }
}
