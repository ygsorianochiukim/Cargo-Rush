<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Middleware;

use App\Domain\Assistant\Services\AssistantService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RestrictAssistantWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken && in_array(AssistantService::ABILITY, $token->abilities, true)) {
            abort_unless($request->isMethodSafe() || $request->routeIs(
                'assistant.bot-status',
                'assistant.office-agents.discord',
                'assistant.office-agents.ask',
                'assistant.test-alert.finish',
                'assistant.receipts.store',
                'assistant.receipts.decide',
                'assistant.receipts.edit-link',
                'assistant.payroll-alerts.delivered',
                'assistant.billing-fuel.store',
                'assistant.billing-fuel.channel',
                'assistant.marketing.review',
                'assistant.budget.link',
                'assistant.budget.delivered',
                'assistant.budget.resolved',
                'assistant.budget.decide',
                'assistant.finance.channel',
                'assistant.finance.review',
                'assistant.finance.settle',
                'assistant.shareholder-resolutions.delivered',
            ), 403);
        }

        return $next($request);
    }
}
