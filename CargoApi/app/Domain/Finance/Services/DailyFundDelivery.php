<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Finance\Mail\DailyCashReport;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

final class DailyFundDelivery
{
    public function __construct(private readonly DiscordFinanceCalendar $discord) {}

    public function emailReady(): bool
    {
        $mailer = config('mail.default');

        return in_array(config("mail.mailers.{$mailer}.transport"), [
            'smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail', 'mailgun',
        ], true);
    }

    /** @param list<string> $lines */
    public function deliver(AssistantSetting $settings, Company $company, string $date, array $lines, bool $manual = false): array
    {
        $email = $this->email($settings->daily_funds_email, $company, $date, $lines);
        try {
            $token = $settings->readableCredential('discord_token');
            if (blank($token)) {
                throw new RuntimeException('Discord token missing.');
            }
            $result = $this->discord->sync($token, $settings->discord_budget_channel_id, $settings->discord_finance_channel_id,
                $date, $lines, funds: true, verifyExisting: $manual);

            return [...$result, 'discord_failed' => false, 'email_status' => $email];
        } catch (HttpClientException|RuntimeException) {
            return ['changes' => 0, 'message_url' => null, 'discord_failed' => true, 'email_status' => $email];
        }
    }

    /** @param list<string> $lines */
    private function email(?string $recipient, Company $company, string $date, array $lines): string
    {
        if (blank($recipient)) {
            return 'disabled';
        }
        if (! $this->emailReady()) {
            return 'unavailable';
        }

        // The caller holds the report lock. A retry can finish Discord without re-emailing this snapshot.
        $key = 'daily-funds:mail:'.hash('sha256', json_encode([$company->id, $recipient, $date, $lines], JSON_THROW_ON_ERROR));
        if (Cache::has($key)) {
            return 'already_sent';
        }
        try {
            $sent = Mail::to($recipient)->send(new DailyCashReport($company->name, $date, $lines));
            if (! $sent) {
                return 'failed';
            }
            Cache::put($key, true, now()->addDays(3));

            return 'sent';
        } catch (Throwable) {
            // Never include the recipient, report contents or SMTP details in an API response.
            return 'failed';
        }
    }
}
