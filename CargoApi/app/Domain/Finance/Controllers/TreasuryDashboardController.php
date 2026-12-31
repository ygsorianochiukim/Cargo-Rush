<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Finance\Services\FinanceQueue;
use App\Domain\Finance\Services\TreasuryDashboard;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TreasuryDashboardController extends ApiController
{
    public function __invoke(Request $request, Tenant $tenant, TreasuryDashboard $dashboard, FinanceQueue $queue): JsonResponse
    {
        $companyId = $tenant->id();
        abort_if($companyId === null || $tenant->isNobody(), 403);

        return $this->payload([
            ...$dashboard->summary($companyId),
            'actions' => $queue->summary($request->user()),
            'can_link_discord' => FinanceQueue::canSettle($request->user()) && AssistantSetting::query()
                ->where('enabled', true)->where('discord_finance_actions', true)->whereNotNull('discord_budget_channel_id')->exists(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
