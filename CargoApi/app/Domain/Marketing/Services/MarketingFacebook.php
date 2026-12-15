<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingProfile;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MarketingFacebook
{
    private const GRAPH = 'https://graph.facebook.com/v27.0';

    public function __construct(private readonly MarketingLeadTracking $leads) {}

    /** @return array{page_id: ?string, token: ?string, token_needs_replacement: bool, reviewer_id: ?string, publish_time: string, second_publish_time: ?string} */
    public function configurationFor(?string $companyId): array
    {
        $profile = $companyId === null ? null : MarketingProfile::query()->where('company_id', $companyId)->first();
        $legacy = $companyId !== null && $companyId === config('services.marketing.facebook_test_company_id')
            && $profile?->facebook_test_page_id === null;
        $tokenNeedsReplacement = false;
        try {
            $token = $legacy ? config('services.marketing.facebook_test_page_token') : $profile?->facebook_test_page_token;
        } catch (DecryptException) {
            $token = null;
            $tokenNeedsReplacement = true;
        }

        return [
            'page_id' => $legacy ? config('services.marketing.facebook_test_page_id') : $profile?->facebook_test_page_id,
            'token' => $token,
            'token_needs_replacement' => $tokenNeedsReplacement,
            'reviewer_id' => $legacy ? config('services.marketing.discord_reviewer_id') : $profile?->discord_reviewer_id,
            'publish_time' => $legacy ? (string) config('services.marketing.publish_time', '09:00') : ($profile?->publish_time ?? '09:00'),
            'second_publish_time' => $profile?->second_publish_time,
        ];
    }

    public function enabled(array $settings): bool
    {
        return $this->pageConfigured($settings)
            && preg_match('/\A[0-9]{17,20}\z/', (string) $settings['reviewer_id']);
    }

    public function pageConfigured(array $settings): bool
    {
        return preg_match('/\A[0-9]{5,20}\z/', (string) $settings['page_id'])
            && filled($settings['token']);
    }

    public function matchesPage(string $page, string $token): bool
    {
        try {
            $identity = $this->client($token)->get(self::GRAPH.'/me', ['fields' => 'id']);
        } catch (ConnectionException) {
            return false;
        }

        return $identity->successful() && $identity->json('id') === $page;
    }

    public function uploadReel(string $page, string $token, string $path): string
    {
        try {
            $session = $this->client($token)->timeout(12)->asForm()
                ->post(self::GRAPH.'/'.$page.'/video_reels', ['upload_phase' => 'start']);
            $id = $session->json('video_id');
            $url = $session->json('upload_url');
            if (! $session->successful() || ! is_string($id) || ! preg_match('/\A[0-9]{1,32}\z/', $id)
                || ! is_string($url) || ! preg_match('~\Ahttps://rupload\.facebook\.com/video-upload/v[0-9]+\.[0-9]+/'.$id.'/?\z~', $url)) {
                throw new RuntimeException('Facebook could not start the reel upload. Check the Page token and its publishing permissions.');
            }

            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException('The approved MP4 could not be opened.');
            }

            try {
                $response = $this->client($token)->withToken($token, 'OAuth')->timeout(30)
                    ->withHeaders(['offset' => '0', 'file_size' => (string) fstat($stream)['size']])
                    ->withBody($stream, 'application/octet-stream')->send('POST', $url);
            } finally {
                fclose($stream);
            }

            if (! $response->successful() || $response->json('success') !== true) {
                throw new RuntimeException('Facebook did not accept the MP4. Check the video and try again.');
            }

            return $id;
        } catch (ConnectionException) {
            throw new RuntimeException('Facebook could not be reached to upload the MP4. Try again.');
        }
    }

    public function finishReel(string $page, string $token, string $video, string $title, ?string $caption): ?bool
    {
        try {
            $response = $this->client($token)->timeout(12)->asForm()->post(self::GRAPH.'/'.$page.'/video_reels', [
                'upload_phase' => 'finish',
                'video_state' => 'PUBLISHED',
                'video_id' => $video,
                'title' => $title,
                ...($caption === null ? [] : ['description' => $caption]),
            ]);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->successful() && $response->json('success') === true) {
            return true;
        }
        if ($response->clientError() && $response->status() !== 408) {
            return false;
        }

        return null;
    }

    public function reelStatus(string $token, string $video): ?string
    {
        try {
            $response = $this->client($token)->timeout(10)->get(self::GRAPH.'/'.$video, ['fields' => 'status']);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful() || ! is_array($status = $response->json('status'))) {
            return null;
        }
        $publishStatus = data_get($status, 'publishing_phase.publish_status');
        if ($publishStatus === 'published') {
            return 'published';
        }
        if ($publishStatus === 'error' || data_get($status, 'publishing_phase.status') === 'error'
            || in_array($status['video_status'] ?? null, ['error', 'expired', 'upload_failed'], true)) {
            return 'failed';
        }

        return 'processing';
    }

    public function publish(MarketingDraft $draft, ?string $hiringPage = null): string
    {
        $settings = $this->configurationFor($draft->company_id);
        $page = $settings['page_id'];
        $hiring = $hiringPage !== null && $draft->marketing_plan_id === null && isset($draft->content['hiring']);
        $validPage = $hiring
            ? $this->pageConfigured($settings) && $page === $hiringPage
            : $this->enabled($settings) && $page === $draft->plan?->facebook_page_id;
        if (! $validPage) {
            throw new RuntimeException('The Facebook test Page configuration changed.');
        }

        if (! $this->matchesPage($page, $settings['token'])) {
            throw new RuntimeException('The Facebook token must belong to the configured test Page.');
        }

        $image = Storage::disk('local')->get($draft->image_path);
        if ($image === null) {
            throw new RuntimeException('The approved marketing graphic is missing.');
        }
        $caption = [$draft->content['hook'], $draft->content['caption'], $draft->content['cta']];
        $contact = $hiring ? null : MarketingContact::forCompany($draft->company);
        $destinations = $hiring ? [] : $this->leads->destinations($draft, $page, forPublication: true);
        if ($contact !== null) {
            $caption[] = $contact['caption'];
        }
        if (isset($destinations['quote'])) {
            $caption[] = 'Request a quote: '.$destinations['quote'];
        }
        if (isset($destinations['messenger'])) {
            $caption[] = 'Message us: '.$this->leads->clickUrl($draft, 'messenger');
            if ($draft->campaign_link_clicks === null) {
                $draft->forceFill(['campaign_link_clicks' => 0])->saveOrFail();
            }
        }
        $mime = $hiring ? (getimagesizefromstring($image)['mime'] ?? 'image/jpeg') : 'image/jpeg';
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $response = $this->client($settings['token'])->attach('source', $image, 'cargorush.'.$extension, ['Content-Type' => $mime])
            ->post(self::GRAPH.'/'.$page.'/photos', [
                'caption' => implode("\n\n", $caption),
                'published' => 'true',
            ]);
        $id = $response->json('post_id') ?? $response->json('id');
        if (! $response->successful() || ! is_string($id) || ! preg_match('/\A[0-9_]{1,64}\z/', $id)) {
            throw new RuntimeException('Facebook did not confirm the photo post (HTTP '.$response->status().').');
        }

        return $id;
    }

    /** @return array<string, int> */
    public function insights(MarketingDraft $draft): array
    {
        $settings = $this->configurationFor($draft->company_id);
        if (! filled($settings['token']) || $settings['page_id'] === null
            || $settings['page_id'] !== $draft->plan?->facebook_page_id) {
            return [];
        }

        $values = [];
        foreach (['facebook_views' => 'post_media_view', 'facebook_clicks' => 'post_clicks'] as $column => $metric) {
            try {
                $response = $this->client($settings['token'])->timeout(10)
                    ->get(self::GRAPH.'/'.rawurlencode($draft->facebook_post_id).'/insights', ['metric' => $metric, 'period' => 'lifetime']);
            } catch (ConnectionException) {
                continue;
            }

            $value = $response->json('data.0.values.0.value');
            if ($response->successful() && $response->json('data.0.name') === $metric && is_int($value) && $value >= 0) {
                $values[$column] = $value;
            }
        }

        return $values;
    }

    private function client(string $token): PendingRequest
    {
        return Http::withToken($token)->withoutRedirecting()->connectTimeout(5)->timeout(20);
    }
}
