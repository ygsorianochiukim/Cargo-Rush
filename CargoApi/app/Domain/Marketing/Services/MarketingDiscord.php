<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingPlan;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class MarketingDiscord
{
    public function checkChannel(string $channelId, string $token): void
    {
        try {
            $response = $this->request($token)->get("https://discord.com/api/v10/channels/{$channelId}");
        } catch (ConnectionException) {
            abort(502, 'Could not reach Discord. Try checking the connection again.');
        }

        $this->ensureSuccessful($response);
        abort_unless(in_array($response->json('type'), [0, 5], true), 422, 'Choose a Discord server text or announcement channel.');
    }

    public function send(MarketingPlan $plan, string $token): void
    {
        if ($plan->first_publish_at !== null) {
            foreach ($plan->drafts as $draft) {
                if ($draft->review_status === 'pending') {
                    $this->sendDraft($plan, $draft, $token);
                }
            }

            return;
        }

        if (! $plan->hasAfternoonPosts()) {
            $this->sendReviewGroup($plan, $plan->drafts, $token, $plan->id,
                'Five-day Facebook plan. Review the five image drafts and approve two or three in Cargo Rush.');

            return;
        }

        foreach ([false, true] as $afternoon) {
            $group = $plan->drafts->filter(fn (MarketingDraft $draft): bool => $draft->plan_day !== null
                && $plan->isAfternoonSlot($draft->plan_day) === $afternoon && $draft->discord_review_message_id === null);
            if ($group->isEmpty()) {
                continue;
            }

            $label = $afternoon ? 'Afternoon' : 'Morning';
            $id = $this->sendReviewGroup($plan, $group, $token, $plan->id.':'.$label,
                "{$label} drafts for the five-day Facebook plan. Review the drafts in Cargo Rush.")->json('id');
            if (! is_string($id) || ! preg_match('/\A[0-9]{17,20}\z/', $id)) {
                throw new RuntimeException('Discord did not return a review message ID.');
            }
            $plan->drafts()->whereKey($group->modelKeys())->update(['discord_review_message_id' => $id]);
        }
    }

    /** @param iterable<MarketingDraft> $drafts */
    private function sendReviewGroup(MarketingPlan $plan, iterable $drafts, string $token, string $nonce, string $message): Response
    {
        $embeds = [];
        $attachments = [];
        $request = $this->request($token);
        $contact = MarketingContact::forCompany($plan->company);

        foreach ($drafts as $draft) {
            $name = 'day-'.$draft->plan_day.'.jpg';
            $index = count($attachments);
            $image = Storage::disk('local')->get($draft->image_path);
            if ($image === null) {
                throw new RuntimeException('A plan image is missing.');
            }

            $attachments[] = ['id' => $index, 'filename' => $name];
            $embeds[] = [
                'title' => $plan->labelForSlot($draft->plan_day).' · '.Str::limit($draft->topic, 100),
                'description' => Str::limit($draft->content['hook'], 120)."\n\n"
                    .Str::limit($draft->content['caption'], 730)."\n\n".Str::limit($draft->content['cta'], 120),
                'image' => ['url' => 'attachment://'.$name],
            ];
            $request->attach('files['.$index.']', $image, $name, ['Content-Type' => 'image/jpeg']);
        }

        $response = $request->post('https://discord.com/api/v10/channels/'.$plan->discord_channel_id.'/messages', [
            'payload_json' => json_encode([
                'content' => $message."\n".$this->reviewUrl($plan)
                    .($contact === null ? '' : "\n\n".$contact['caption']),
                'embeds' => $embeds,
                'attachments' => $attachments,
                'allowed_mentions' => ['parse' => []],
                'nonce' => substr(hash('sha256', $nonce), 0, 24),
                'enforce_nonce' => true,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);

        $this->ensureSuccessful($response);

        return $response;
    }

    public function sendDraft(MarketingPlan $plan, MarketingDraft $draft, string $token): void
    {
        if ($draft->discord_review_message_id !== null) {
            return;
        }
        $image = Storage::disk('local')->get($draft->image_path);
        if ($image === null) {
            throw new RuntimeException('A plan image is missing.');
        }

        $name = 'day-'.$draft->plan_day.'.jpg';
        $buttons = [];
        foreach (['confirm' => ['Confirm', 3], 'post_now' => ['Post now', 1], 'reject' => ['Reject', 4], 'retry' => ['Retry this post', 2]] as $action => [$label, $style]) {
            $buttons[] = ['type' => 2, 'style' => $style, 'label' => $label,
                'custom_id' => "marketing:{$draft->id}:{$draft->review_revision}:{$action}"];
        }

        $date = $draft->publish_at->setTimezone('Asia/Manila')->format('F j, Y, g:i A');
        $url = $this->reviewUrl($plan);
        $contact = MarketingContact::forCompany($plan->company);
        $replacement = $draft->replaces_draft_id !== null ? 'Replacement draft · ' : '';
        $response = $this->request($token)->timeout(10)
            ->retry(
                2,
                static fn (int $attempt, RequestException $error): int => min(5000, max(250, (int) ceil((float) ($error->response->header('Retry-After') ?: 1) * 1000))),
                static fn (Exception $error): bool => $error instanceof RequestException && $error->response->status() === 429,
                throw: false,
            )
            ->attach('files[0]', $image, $name, ['Content-Type' => 'image/jpeg'])
            ->post('https://discord.com/api/v10/channels/'.$plan->discord_channel_id.'/messages', [
                'payload_json' => json_encode([
                    'content' => "{$replacement}Facebook test Page · {$date} Manila time\n".$url,
                    'embeds' => [[
                        'title' => $plan->labelForSlot($draft->plan_day).' · '.Str::limit($draft->topic, 100),
                        'description' => implode("\n\n", [
                            $draft->content['hook'],
                            $draft->content['caption'],
                            $draft->content['cta'],
                            ...($contact === null ? [] : [$contact['caption']]),
                        ]),
                        'image' => ['url' => 'attachment://'.$name],
                    ]],
                    'components' => [['type' => 1, 'components' => $buttons]],
                    'attachments' => [['id' => 0, 'filename' => $name]],
                    'allowed_mentions' => ['parse' => []],
                    'nonce' => substr(hash('sha256', $draft->id.':'.$draft->review_revision.':'.$image), 0, 24),
                    'enforce_nonce' => true,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        $this->ensureSuccessful($response);
        $id = $response->json('id');
        if (! is_string($id) || ! preg_match('/\A[0-9]{17,20}\z/', $id)) {
            throw new RuntimeException('Discord did not return a review message ID.');
        }
        $draft->forceFill(['discord_review_message_id' => $id])->saveOrFail();
    }

    private function reviewUrl(MarketingPlan $plan): string
    {
        $origin = config('app.marketing_url') ?: config('app.frontend_url');

        return rtrim($origin, '/').'/marketing?plan='.$plan->id;
    }

    private function request(string $token): PendingRequest
    {
        return Http::withToken($token, 'Bot')->withoutRedirecting()->connectTimeout(5)->timeout(25);
    }

    private function ensureSuccessful(Response $response): void
    {
        if (! $response->successful()) {
            $message = $response->status() === 401
                ? 'Discord rejected the bot token. Update it in Marketing Publishing settings, then retry delivery.'
                : match ((int) $response->json('code')) {
                    10003 => 'Discord could not find the review channel. Check the saved channel ID.',
                    50001 => 'The bot cannot access this Discord channel. Grant it View Channel and retry.',
                    50013 => 'The bot lacks permission to send this Discord review. Check Send Messages, Embed Links, and Attach Files.',
                    40005 => 'Discord rejected the review because its attachments were too large.',
                    50035 => 'Discord rejected the review message format.',
                    default => 'Discord declined the review (HTTP '.$response->status().'). Check the bot connection and channel.',
                };

            abort(502, $message);
        }
    }
}
