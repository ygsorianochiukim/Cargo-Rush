<?php

declare(strict_types=1);

namespace App\Domain\Automation\Controllers;

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Assistant\Services\DiscordTestAlert;
use App\Domain\Automation\Requests\AutomationBotSettingsRequest;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Services\DailyFundDelivery;
use App\Domain\Finance\Services\DailyFundReport;
use App\Domain\Finance\Services\DiscordDailyFunds;
use App\Domain\Finance\Services\DiscordFinanceCalendar;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

class AutomationBotController extends ApiController
{
    public function __construct(private readonly AssistantService $assistant, private readonly DiscordTestAlert $testAlert, private readonly DailyFundDelivery $delivery) {}

    public function show(Request $request): JsonResponse
    {
        $this->requireOperator($request);

        return $this->configuration($request);
    }

    public function update(AutomationBotSettingsRequest $request): JsonResponse
    {
        $this->requireOperator($request);
        if ($request->exists('daily_funds_email')) {
            abort_unless($request->user()->hasPermission('finance.manage'), 403);
        }
        $this->assistant->update($request->validated());

        return $this->configuration($request);
    }

    public function test(Request $request): JsonResponse
    {
        $this->requireOperator($request);
        $input = $request->validate(['target' => ['required', 'in:finance,hr']]);

        return $this->payload($this->testAlert->queue($input['target']))->setStatusCode(202);
    }

    public function dailyFunds(Request $request, Tenant $tenant, DailyFundReport $ledger, DiscordDailyFunds $format, DiscordFinanceCalendar $discord): JsonResponse
    {
        $this->requireOperator($request);
        abort_unless(config('services.discord.manual_daily_funds'), 403, 'Manual reports are disabled.');
        $input = $request->validate([
            'period' => ['required', 'in:yesterday,today'],
            'action' => ['required', 'in:preview,send'],
            'confirm_email' => ['sometimes', 'nullable', 'string', 'max:254', 'email:filter'],
            'preview_key' => ['required_if:action,send', 'string', 'size:64'],
        ]);
        $company = $tenant->company();
        abort_unless($company && ! $tenant->isNobody(), 403);
        $settings = $this->assistant->settings();
        $channel = $settings->discord_budget_channel_id;
        abort_unless($settings->enabled && $settings->discord_finance_actions && $channel, 422,
            'Enable Finance approvals and save a private Budget approvals channel first.');
        $token = $settings->readableCredential('discord_token');
        abort_if(blank($token), 422, 'Save a Discord bot token in Assistant Settings first.');

        $partial = $input['period'] === 'today';
        $date = now(BillingCutoff::TIMEZONE)->subDays($partial ? 0 : 1)->toDateString();
        $sending = $input['action'] === 'send';
        // A preview must never cause the scheduled delivery to skip its run.
        $lock = $sending ? Cache::lock("daily-funds:{$channel}:{$date}", 180) : null;
        if ($lock && ! $lock->get()) {
            abort(409, 'This report is running. Try again shortly.');
        }
        try {
            $report = $ledger->forDay($company, $date);
            abort_unless($report['closing'], 422, 'Set up the company fund accounts in Cash Flow first.');
            $lines = $format->lines($report);
            if ($partial) {
                $lines[0] .= ' · In progress';
            }
            // Rebuild on send so edits to either the ledger or the destination require a new preview.
            $recipient = $settings->daily_funds_email;
            $ready = $this->delivery->emailReady();
            $key = hash('sha256', json_encode([$company->id, $channel, $recipient, $ready, $date, $lines], JSON_THROW_ON_ERROR));
            if ($sending) {
                abort_unless(hash_equals($key, $input['preview_key']) && ($input['confirm_email'] ?? null) === ($ready ? $recipient : null),
                    409, 'The report or destination changed. Run a new preview before sending.');

                return $this->payload($this->delivery->deliver($settings, $company, $date, $lines, manual: true))
                    ->header('Cache-Control', 'private, no-store');
            }
            try {
                $destination = $discord->destination($token, $channel, $settings->discord_finance_channel_id);
            } catch (HttpClientException|RuntimeException) {
                abort(502, 'Could not verify Discord. Check the private channel and bot permissions.');
            }

            return $this->payload([
                'date' => $date, 'channel' => $destination['name'] ?? $channel,
                'email' => $recipient, 'email_ready' => $ready,
                'preview_key' => $key, 'lines' => $lines,
            ])->header('Cache-Control', 'private, no-store');
        } finally {
            $lock?->release();
        }
    }

    private function configuration(Request $request): JsonResponse
    {
        return $this->payload([
            ...$this->assistant->automationSettings(),
            'test_alert' => $this->testAlert->latest(),
            ...($request->user()->hasPermission('finance.manage') ? [
                'daily_funds_email' => $this->assistant->settings()->daily_funds_email,
                'daily_funds_email_ready' => $this->delivery->emailReady(),
            ] : []),
            'manual_daily_funds' => config('services.discord.manual_daily_funds') && $request->user()->hasPermission('finance.view'),
        ]);
    }

    private function requireOperator(Request $request): void
    {
        $token = $request->user()->currentAccessToken();
        abort_if($token instanceof PersonalAccessToken && in_array(AssistantService::ABILITY, $token->abilities, true), 403);
    }
}
