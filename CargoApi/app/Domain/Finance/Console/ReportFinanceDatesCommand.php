<?php

declare(strict_types=1);

namespace App\Domain\Finance\Console;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Services\DailyFundDelivery;
use App\Domain\Finance\Services\DailyFundReport;
use App\Domain\Finance\Services\DiscordDailyFunds;
use App\Domain\Finance\Services\DiscordFinanceCalendar;
use App\Domain\Finance\Services\FinanceCalendar;
use App\Domain\Tenancy\Console\Concerns\RunsPerCompany;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

class ReportFinanceDatesCommand extends Command
{
    use RunsPerCompany;

    protected $signature = 'cargo:finance-dates {--company= : Limit the report to one company code} {--preview : Print without sending}
        {--daily-funds : Report today\'s posted cash movements in Manila instead of upcoming deadlines}';

    protected $description = 'Post or update the Manila daily due dates and cutoff report in the private finance approvals channel';

    public function handle(FinanceCalendar $calendar, DiscordFinanceCalendar $discord, DailyFundReport $ledger, DiscordDailyFunds $format, DailyFundDelivery $delivery): int
    {
        $funds = (bool) $this->option('daily-funds');
        $asOf = now(BillingCutoff::TIMEZONE)->toImmutable();
        $date = $asOf->toDateString();

        return $this->eachCompany(function (Company $company) use ($calendar, $discord, $date, $funds, $ledger, $format, $asOf, $delivery): void {
            $settings = AssistantSetting::query()->where('enabled', true)->where('discord_finance_actions', true)
                ->whereNotNull('discord_budget_channel_id')->first();
            if (! $settings) {
                return;
            }
            if ($funds) {
                $lines = $format->lines($ledger->forDay($company, $date, $asOf));
                $lines[0] .= ' · As of '.$asOf->format('g:i A').' Manila time';
            } else {
                $lines = $calendar->lines($company, $date);
            }
            if ($this->option('preview')) {
                $this->output->writeln(implode("\n", $lines), OutputInterface::OUTPUT_RAW);

                return;
            }
            $channel = $settings->discord_budget_channel_id;
            $lock = Cache::lock(($funds ? 'daily-funds' : 'finance-calendar').":{$channel}:{$date}", 180);
            if (! $lock->get()) {
                return;
            }
            try {
                $settings->refresh();
                if (! $settings->enabled || ! $settings->discord_finance_actions || $settings->discord_budget_channel_id !== $channel) {
                    return;
                }
                if ($funds) {
                    $result = $delivery->deliver($settings, $company, $date, $lines);
                    $discordStatus = $result['discord_failed'] ? 'unconfirmed' : 'confirmed';
                    $status = "Daily funds for {$date} · Discord {$discordStatus} · Email {$result['email_status']}";
                    if ($result['discord_failed'] || in_array($result['email_status'], ['failed', 'unavailable'], true)) {
                        throw new RuntimeException($status);
                    }
                    $this->info($status);

                    return;
                }
                $token = $settings->readableCredential('discord_token');
                if (blank($token)) {
                    throw new RuntimeException('Save a valid Discord bot token in Assistant Settings.');
                }
                $changes = $discord->sync($token, $channel, $settings->discord_finance_channel_id, $date, $lines)['changes'];
                $this->info("Finance calendar for {$date} · {$changes} message(s) posted or updated.");
            } finally {
                $lock->release();
            }
        }, $this->option('company'));
    }
}
