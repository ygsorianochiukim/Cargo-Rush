<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Finance\Services\DiscordFinanceCalendar;
use App\Domain\Payroll\Models\PayrollFundRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CashAdvanceDiscord
{
    public function __construct(
        private readonly AssistantService $assistant,
        private readonly DiscordFinanceCalendar $channels,
    ) {}

    public function notifyIfOffline(string $id): void
    {
        // The bot normally polls every five seconds and reports its status every minute.
        $status = $this->assistant->status();
        if (($status['state'] ?? null) === 'online' && empty($status['budget_error'])
            && Carbon::parse($status['reported_at'])->gt(now()->subMinutes(2))) {
            return;
        }

        $settings = AssistantSetting::query()->where('enabled', true)->first();
        $channel = $settings?->discord_budget_channel_id;
        $token = $settings?->readableCredential('discord_token');
        if (! $channel || ! $token) {
            return;
        }

        $row = PayrollFundRequest::query()->where('kind', 'cash_advance')->where('status', 'pending')
            ->whereNull('discord_message_id')->find($id);
        if (! $row) {
            return;
        }

        try {
            $this->channels->destination($token, $channel, $settings->discord_finance_channel_id);
            $response = Http::withToken($token, 'Bot')->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->post("https://discord.com/api/v10/channels/{$channel}/messages", [
                    ...$this->card($row, $settings),
                    // Match the bot's nonce if it reconnects while the API is posting.
                    'nonce' => substr(hash('sha256', "budget:{$channel}:{$id}"), 0, 24),
                    'enforce_nonce' => true,
                ]);
            $message = $response->json('id');
            if (! $response->successful() || ! is_string($message) || ! preg_match('/^[1-9][0-9]{16,19}$/D', $message)) {
                throw new \RuntimeException('Discord did not acknowledge the cash advance.');
            }
        } catch (Throwable $error) {
            // Leave the request available for the bot without logging payroll data or Discord responses.
            Log::warning('Cash advance Discord notification failed.', ['request_id' => $id, 'error' => $error::class]);

            return;
        }

        PayrollFundRequest::query()->whereKey($id)->whereNull('discord_message_id')
            ->update(['discord_channel_id' => $channel, 'discord_message_id' => $message]);
    }

    public function card(PayrollFundRequest $row, AssistantSetting $settings): array
    {
        $name = $row->employee ? trim($row->employee->first_name.' '.$row->employee->last_name) : $row->requester?->name;
        $direct = $row->kind === 'cash_advance' && $row->status === 'pending' && $settings->allowsChannelCashAdvanceDecisions();
        $fields = [
            ['name' => 'Employee', 'value' => $name ?: 'Employee', 'inline' => true],
            ['name' => 'Amount', 'value' => '₱'.number_format($row->amount_cents / 100, 2), 'inline' => true],
        ];
        if ($direct && filled($row->note)) {
            $fields[] = ['name' => 'Reason', 'value' => addcslashes($row->note, '\\*_~`|[]<>')];
        }

        return [
            'embeds' => [[
                'title' => $direct ? 'Cash advance · Pending approval' : 'Cash advance · OIC approval requested',
                'color' => 0xE0A32E,
                'description' => $direct
                    ? 'Approval does not send money. Release funds separately in Cargo Rush under **Fund releases**.'
                    : 'Review this request in the Cargo Rush app under **Cash advance → Awaiting your approval**.',
                'fields' => $fields,
                'footer' => ['text' => $row->id],
            ]],
            'components' => $direct ? [['type' => 1, 'components' => [
                ['type' => 2, 'style' => 3, 'label' => 'Approve', 'custom_id' => "cash-advance:{$row->id}:approved"],
                ['type' => 2, 'style' => 4, 'label' => 'Decline', 'custom_id' => "cash-advance:{$row->id}:declined"],
            ]]] : [],
            'allowed_mentions' => ['parse' => []],
        ];
    }
}
