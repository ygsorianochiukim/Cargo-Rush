<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingReel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MarketingPostingActivity
{
    public function forRange(CarbonImmutable $start, int $days, CarbonImmutable $now): array
    {
        $previousStart = $start->subDays($days);
        $from = $previousStart->utc();
        $to = $now->utc();
        $drafts = MarketingDraft::query()->where('review_status', 'published');
        $postDay = $this->manilaDay('COALESCE(published_at, publish_at)');
        $posts = (clone $drafts)->where(function ($query) use ($from, $to): void {
            $query->whereBetween('published_at', [$from, $to])
                ->orWhere(fn ($legacy) => $legacy->whereNull('published_at')->whereBetween('publish_at', [$from, $to]));
        })->selectRaw("$postDay AS day,
            SUM(CASE WHEN marketing_plan_id IS NULL THEN 1 ELSE 0 END) AS single_posts,
            SUM(CASE WHEN marketing_plan_id IS NOT NULL THEN 1 ELSE 0 END) AS campaign_posts,
            SUM(CASE WHEN published_at IS NULL THEN 1 ELSE 0 END) AS estimated")
            ->groupByRaw($postDay)->get()->keyBy('day');

        $reelDay = $this->manilaDay('published_at');
        $publishedReels = MarketingReel::query()->where('status', 'published');
        $reels = (clone $publishedReels)->whereBetween('published_at', [$from, $to])
            ->selectRaw("$reelDay AS day, COUNT(*) AS total")
            ->groupByRaw($reelDay)->pluck('total', 'day');

        $period = fn (CarbonImmutable $begin): array => array_map(function (int $offset) use ($begin, $posts, $reels): array {
            $date = $begin->addDays($offset)->toDateString();
            $post = $posts->get($date);

            return [
                'date' => $date,
                'campaign_posts' => (int) ($post->campaign_posts ?? 0),
                'single_posts' => (int) ($post->single_posts ?? 0),
                'reels' => (int) ($reels[$date] ?? 0),
            ];
        }, range(0, $days - 1));

        return [
            'current' => $period($start),
            'previous' => $period($previousStart),
            'estimated_posts' => (int) $posts->sum('estimated'),
            'undated_posts' => $drafts->whereNull('published_at')->whereNull('publish_at')->count()
                + $publishedReels->whereNull('published_at')->count(),
        ];
    }

    private function manilaDay(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "date($column, '+8 hours')"
            : "date(date_add($column, interval 8 hour))";
    }
}
