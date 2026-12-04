<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PhilippinesTrends
{
    public const RSS = 'https://trends.google.com/trending/rss?geo=PH';

    public const LOGISTICS_RSS = 'https://news.google.com/rss/search?q=Philippines+%28trucking+OR+logistics+OR+freight+OR+delivery%29+when%3A7d&hl=en-PH&gl=PH&ceid=PH%3Aen';

    /** @return list<array{topic: string, source: string, checked_at: string, url?: string, published_at?: string}> */
    public function current(bool $includeLogistics = false): array
    {
        $trends = $this->read(self::RSS, limit: 20);
        if (! $includeLogistics) {
            return $trends;
        }

        return [...$this->read(self::LOGISTICS_RSS, limit: 10, logistics: true), ...array_slice($trends, 0, 10)];
    }

    private function read(string $url, int $limit, bool $logistics = false): array
    {
        try {
            $response = Http::connectTimeout(3)->timeout(5)->get($url);
        } catch (ConnectionException) {
            return [];
        }

        $xml = $response->successful()
            ? @simplexml_load_string($response->body(), \SimpleXMLElement::class, LIBXML_NONET)
            : false;

        if ($xml === false || ! isset($xml->channel)) {
            return [];
        }

        $checkedAt = now()->toIso8601String();
        $trends = [];
        $seen = [];

        foreach ($xml->channel->item as $item) {
            $topic = Str::limit(trim((string) $item->title), 150);
            if ($topic === '' || isset($seen[Str::lower($topic)])) {
                continue;
            }

            $source = 'Google Trends Philippines';
            $reference = [];
            if ($logistics) {
                $published = strtotime((string) $item->pubDate);
                $link = trim((string) $item->link);
                if ($published === false || $published < now()->subDays(7)->timestamp || $published > now()->timestamp
                    || ! str_starts_with($link, 'https://news.google.com/')) {
                    continue;
                }
                $source = Str::limit(trim((string) $item->source), 100) ?: 'Google News Philippines';
                $reference = ['url' => $link, 'published_at' => gmdate(DATE_ATOM, $published)];
            }

            $seen[Str::lower($topic)] = true;
            $trends[] = ['topic' => $topic, 'source' => $source, 'checked_at' => $checkedAt, ...$reference];
            if (count($trends) >= $limit) {
                break;
            }
        }

        return $trends;
    }
}
