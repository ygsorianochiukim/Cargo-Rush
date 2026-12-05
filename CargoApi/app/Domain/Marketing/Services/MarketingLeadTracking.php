<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

class MarketingLeadTracking
{
    /** @return array<string, string> */
    public function destinations(MarketingDraft $draft, ?string $page, bool $forPublication = false): array
    {
        $contact = MarketingContact::forCompany($draft->company);
        $query = http_build_query([
            'utm_source' => 'facebook',
            'utm_medium' => 'organic_social',
            'utm_campaign' => 'cargorush',
            'utm_content' => $draft->id,
        ]);
        $links = $contact === null ? [] : ['website' => $contact['website'].'?'.$query];
        if ($forPublication && $draft->company_id !== config('services.marketing.leads_company_id')) {
            return $links;
        }

        $quote = config('services.marketing.quote_url');
        if (is_string($quote) && str_starts_with($quote, 'https://')
            && (! $forPublication || filled(config('services.marketing.quote_webhook_token')))) {
            $links['quote'] = $quote.(str_contains($quote, '?') ? '&' : '?').$query;
        }
        $messengerConfigured = filled(config('services.marketing.messenger_app_secret'))
            && filled(config('services.marketing.messenger_verify_token'));
        if ($page !== null && preg_match('/\A[0-9]{5,20}\z/', $page) && (! $forPublication || $messengerConfigured)) {
            $links['messenger'] = 'https://m.me/'.$page.'?ref=cr_'.$draft->id;
        }

        return $links;
    }

    public function clickUrl(MarketingDraft $draft, string $link): string
    {
        return rtrim((string) config('app.url'), '/').URL::signedRoute('marketing.click', ['id' => $draft->id, 'link' => $link], absolute: false);
    }

    public function quote(string $reference, ?string $source, array $details = []): MarketingLead
    {
        $draft = $this->publishedDraft($source);

        return MarketingLead::query()->firstOrCreate([
            'channel' => 'website',
            'event_key' => hash('sha256', $reference),
        ], ['marketing_draft_id' => $draft?->id, 'reference' => $reference, ...$details]);
    }

    public function messenger(string $company, string $page, array $event): void
    {
        $sender = data_get($event, 'sender.id');
        if (! is_string($sender) || ! preg_match('/\A[0-9]{5,30}\z/', $sender)
            || data_get($event, 'recipient.id') !== $page || data_get($event, 'message.is_echo') === true) {
            return;
        }

        $contact = hash_hmac('sha256', "{$company}:{$page}:{$sender}", (string) config('app.key'));
        $key = 'marketing-messenger-referral:'.$contact;
        $ref = data_get($event, 'referral.ref') ?? data_get($event, 'postback.referral.ref') ?? data_get($event, 'message.referral.ref');
        $timestamp = $event['timestamp'] ?? null;
        if (is_string($ref) && preg_match('/\Acr_([0-9A-HJKMNP-TV-Z]{26})\z/i', $ref, $parts) && is_int($timestamp)) {
            $draft = $this->publishedDraft($parts[1], $page);
            $cached = Cache::get($key);
            if ($draft !== null && $timestamp >= ($cached['timestamp'] ?? 0)) {
                Cache::put($key, ['draft_id' => $draft->id, 'timestamp' => $timestamp], now()->addDay());
            }
        }

        $messageId = data_get($event, 'message.mid');
        if (! is_string($messageId) || $messageId === '' || ! is_int($timestamp)) {
            return;
        }
        $referral = Cache::get($key);
        $source = $referral !== null && $timestamp >= $referral['timestamp'] && $timestamp - $referral['timestamp'] <= 86_400_000
            ? $referral['draft_id'] : null;
        $draft = $this->publishedDraft($source, $page);
        MarketingLead::query()->firstOrCreate([
            'channel' => 'messenger',
            'event_key' => hash('sha256', $contact.':'.($draft?->id ?? 'unattributed')),
        ], ['marketing_draft_id' => $draft?->id]);
    }

    private function publishedDraft(?string $id, ?string $page = null): ?MarketingDraft
    {
        if ($id === null) {
            return null;
        }

        return MarketingDraft::query()->whereKey($id)->where('review_status', 'published')->whereNotNull('facebook_post_id')
            ->when($page !== null, fn ($query) => $query->whereRelation('plan', 'facebook_page_id', $page))->first();
    }
}
