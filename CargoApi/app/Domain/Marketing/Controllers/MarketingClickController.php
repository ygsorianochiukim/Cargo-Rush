<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Services\MarketingLeadTracking;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MarketingClickController
{
    public function __invoke(Request $request, string $id, string $link, Tenant $tenant, MarketingLeadTracking $tracking): RedirectResponse
    {
        $draft = MarketingDraft::acrossCompanies()->where('review_status', 'published')->whereNotNull('facebook_post_id')->findOrFail($id);

        return $tenant->use($draft->company_id, function () use ($request, $draft, $link, $tracking): RedirectResponse {
            $destination = $tracking->destinations($draft, $draft->plan?->facebook_page_id)[$link] ?? null;
            abort_unless($destination !== null, 404);

            // Browsers mark real user-initiated navigations. Preview fetchers and HEAD requests still get the destination.
            if ($request->isMethod('GET') && $request->header('Sec-Fetch-User') === '?1') {
                MarketingDraft::query()->whereKey($draft->id)->whereNotNull('campaign_link_clicks')->increment('campaign_link_clicks');
            }

            return redirect()->away($destination, 302, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        });
    }
}
