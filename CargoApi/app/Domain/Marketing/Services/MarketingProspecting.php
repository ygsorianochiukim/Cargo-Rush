<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MarketingProspecting
{
    public function search(string $sector, string $region): array
    {
        $key = (string) config('services.marketing.brave_search_key');
        abort_if($key === '', 503, 'Business search needs a Brave Search API key.');

        try {
            $response = Http::acceptJson()->withHeader('X-Subscription-Token', $key)
                ->withoutRedirecting()->connectTimeout(4)->timeout(12)
                ->get('https://api.search.brave.com/res/v1/web/search', [
                    'q' => "{$sector} {$region} Philippines company contact email",
                    'count' => 15,
                    'search_lang' => 'en',
                    'extra_snippets' => 'true',
                    'text_decorations' => 'false',
                ]);
        } catch (ConnectionException) {
            abort(502, 'Business search is temporarily unavailable.');
        }
        abort_unless($response->successful(), 502, 'Business search rejected the request. Check the search connection.');

        $results = [];
        foreach ((array) $response->json('web.results') as $result) {
            if (! is_array($result) || ! is_string($result['url'] ?? null)) {
                continue;
            }
            $url = $result['url'];
            $domain = $this->domain($url);
            if ($domain === null || strlen($url) > 1000) {
                continue;
            }
            $description = $this->text($result['description'] ?? '');
            $excerpts = array_map($this->text(...), (array) ($result['extra_snippets'] ?? []));
            preg_match_all('/[a-z0-9._+%-]+@[a-z0-9.-]+\.[a-z]{2,}/i', implode(' ', [$description, ...$excerpts]), $matches);
            $email = collect($matches[0])->map(fn (string $address) => strtolower($address))
                ->first(fn (string $address) => $this->isBusinessEmail($address, $domain));

            if (! isset($results[$domain]) || ($results[$domain]['email'] === null && $email !== null)) {
                $results[$domain] = [
                    'name' => Str::limit($this->text($result['title'] ?? '') ?: $domain, 160, ''),
                    'domain' => $domain,
                    'source_url' => $url,
                    'excerpt' => Str::limit($description, 250),
                    'email' => $email,
                ];
            }
        }

        return array_values($results);
    }

    public function domain(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }
        $host = (string) ($parts['host'] ?? '');
        $domain = preg_replace('/^www\./i', '', strtolower($host));
        if (! preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}\z/', $domain)
            || str_contains($domain, '..')
            || Str::endsWith($domain, ['.local', '.internal', '.test', '.invalid', '.example'])) {
            return null;
        }
        foreach (['facebook.com', 'linkedin.com', 'instagram.com', 'youtube.com', 'google.com', 'cargorush-logistics.com'] as $excluded) {
            if ($domain === $excluded || str_ends_with($domain, '.'.$excluded)) {
                return null;
            }
        }

        return $domain;
    }

    public function isBusinessEmail(string $email, string $domain): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        [$mailbox, $host] = explode('@', strtolower($email), 2);

        return $host === $domain && in_array($mailbox,
            ['accounts', 'business', 'contact', 'enquiries', 'hello', 'info', 'inquiries', 'logistics',
                'marketing', 'office', 'operations', 'procurement', 'purchasing', 'sales', 'support'], true);
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? Str::squish(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }
}
