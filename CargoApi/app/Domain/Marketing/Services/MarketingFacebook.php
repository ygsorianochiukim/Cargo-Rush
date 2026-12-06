<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingProfile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MarketingFacebook
{
    private const GRAPH = 'https://graph.facebook.com/v27.0';

    public function __construct(private readonly MarketingLeadTracking $leads) {}

    /** @return array{page_id: ?string, token: ?string, reviewer_id: ?string, publish_time: string} */
    public function configurationFor(?string $companyId): array
    {
        $profile = $companyId === null ? null : MarketingProfile::query()->where('company_id', $companyId)->first();
        $legacy = $companyId !== null && $companyId === config('services.marketing.facebook_test_company_id')
            && $profile?->facebook_test_page_id === null;

        return [
            'page_id' => $legacy ? config('services.marketing.facebook_test_page_id') : $profile?->facebook_test_page_id,
            'token' => $legacy ? config('services.marketing.facebook_test_page_token') : $profile?->facebook_test_page_token,
            'reviewer_id' => $legacy ? config('services.marketing.discord_reviewer_id') : $profile?->discord_reviewer_id,
            'publish_time' => $legacy ? (string) config('services.marketing.publish_time', '09:00') : ($profile?->publish_time ?? '09:00'),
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
