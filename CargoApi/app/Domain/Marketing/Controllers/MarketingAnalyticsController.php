<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\MarketingPostingActivity;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MarketingAnalyticsController extends ApiController
{
    public function __invoke(Request $request, Tenant $tenant, MarketingPostingActivity $posting): JsonResponse
    {
        $input = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        abort_if($tenant->id() === null, 403);

        $days = (int) ($input['days'] ?? 30);
        $now = now('Asia/Manila')->toImmutable();
        $today = $now->startOfDay();
        $start = $today->subDays($days - 1);
        $previousLeadTotal = MarketingLead::query()
            ->where('created_at', '>=', $start->subDays($days)->utc())
            ->where('created_at', '<', $start->utc())
            ->count();
        $leads = MarketingLead::query()->where('created_at', '>=', $start->utc());
        $groups = (clone $leads)->selectRaw('channel, status, website_form, COUNT(*) AS total')
            ->groupBy('channel', 'status', 'website_form')->get();
        $total = (int) $groups->sum('total');
        $stages = $groups->groupBy('status')->map->sum('total');
        $sources = $groups->groupBy('channel')->map->sum('total');
        $forms = $groups->where('channel', 'website')->groupBy('website_form')->map->sum('total');
        $manilaDay = DB::connection()->getDriverName() === 'sqlite'
            ? "date(created_at, '+8 hours')" : 'date(date_add(created_at, interval 8 hour))';
        $dailyLeads = (clone $leads)->selectRaw("$manilaDay AS day, COUNT(*) AS total")
            ->groupByRaw($manilaDay)->pluck('total', 'day');

        $website = DB::table('marketing_website_activity')->where('company_id', $tenant->id());
        $activity = (clone $website)->whereBetween('activity_date', [$start->toDateString(), $today->toDateString()]);
        $events = (clone $activity)->groupBy('event')->selectRaw('event, SUM(total) AS count')->pluck('count', 'event');
        $views = (clone $activity)->where('event', 'view');
        $dailyViews = (clone $views)->groupBy('activity_date')->selectRaw('activity_date, SUM(total) AS count')->pluck('count', 'activity_date');
        $topPages = $views->groupBy('path')->selectRaw('path, SUM(total) AS views')
            ->orderByDesc('views')->orderBy('path')->get()->map(fn ($row) => ['path' => $row->path, 'views' => (int) $row->views]);
        $topPosts = MarketingDraft::query()
            ->withCount(['leads' => fn ($query) => $query->where('created_at', '>=', $start->utc())])
            ->whereHas('leads', fn ($query) => $query->where('created_at', '>=', $start->utc()))
            ->orderByDesc('leads_count')->orderByDesc('id')->limit(10)->get()
            ->map(fn (MarketingDraft $draft) => [
                'id' => $draft->id,
                'topic' => $draft->topic,
                'leads' => $draft->leads_count,
            ]);

        return $this->payload([
            'days' => $days,
            'posting' => $posting->forRange($start, $days, $now),
            'engagement' => MarketingDraft::publishedEngagement(),
            'lead_total' => $total,
            'previous_lead_total' => $previousLeadTotal,
            'unattributed' => (clone $leads)->whereNull('marketing_draft_id')->count(),
            'stages' => array_map(fn (string $stage) => ['key' => $stage, 'total' => (int) ($stages[$stage] ?? 0)], MarketingLead::STATUSES),
            'sources' => array_map(fn (string $source) => ['key' => $source, 'total' => (int) ($sources[$source] ?? 0)], ['website', 'messenger', 'manual']),
            'website' => [
                'received_data' => $website->exists(),
                'views' => (int) ($events['view'] ?? 0),
                'forms' => [
                    'quote' => (int) ($forms['quote'] ?? 0),
                    'contact' => (int) ($forms['contact'] ?? 0),
                    'unspecified' => (int) ($forms[''] ?? 0),
                ],
                'clicks' => array_map(fn (string $event) => ['key' => $event, 'total' => (int) ($events[$event] ?? 0)],
                    ['quote_click', 'contact_click', 'phone_click', 'email_click', 'messenger_click']),
                'pages' => $topPages->all(),
            ],
            'daily' => array_map(function (int $offset) use ($start, $dailyLeads, $dailyViews): array {
                $date = $start->addDays($offset)->toDateString();

                return ['date' => $date, 'leads' => (int) ($dailyLeads[$date] ?? 0), 'views' => (int) ($dailyViews[$date] ?? 0)];
            }, range(0, $days - 1)),
            'top_posts' => $topPosts->all(),
        ]);
    }
}
