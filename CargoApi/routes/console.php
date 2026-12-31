<?php

use App\Domain\Billing\Services\ScheduledBillingNotifications;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Services\OwnerDocumentEmails;
use App\Domain\Hr\Models\JobInterview;
use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Marketing\Jobs\PublishMarketingDraft;
use App\Domain\Marketing\Jobs\ReviseMarketingDraft;
use App\Domain\Marketing\Jobs\SyncMarketingInsights;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Services\OwnerTripPushes;
use Database\Seeders\LiveCrewAccountsSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('cargo:preview-crew-logins {--summary : Only print totals}', function (Tenant $tenant, StaffAccountService $accounts, LiveCrewAccountsSeeder $seeder): int {
    try {
        $seeder->setCommand($this)->preview($tenant, $accounts, (bool) $this->option('summary'));
    } catch (RuntimeException $error) {
        $this->error($error->getMessage());

        return 1;
    }

    return 0;
})->purpose('Preview the live driver and helper logins without writing accounts');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('cargo:interviews-import {sqlite : Path to the former Cargo Interview database} {company : Destination company code}', function (Tenant $tenant): int {
    $path = realpath($this->argument('sqlite'));
    $company = Company::query()->active()->where('code', $this->argument('company'))->first();
    if (! $path || ! is_file($path) || ! $company) {
        $this->error('Provide an existing SQLite file and an active company code.');

        return 1;
    }

    try {
        $sqlite = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sqlite->exec('PRAGMA query_only = ON');
        $rows = $sqlite->query('SELECT * FROM interviews');
        $count = $tenant->use($company, fn () => DB::transaction(function () use ($rows): int {
            $count = 0;
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                if (! Str::isUuid($row['id'])) {
                    throw new UnexpectedValueException('Invalid interview identifier.');
                }
                $application = json_decode($row['application'], true, flags: JSON_THROW_ON_ERROR);
                $application['positionTitle'] ??= match ($application['role']) {
                    'driver' => 'Driver', 'dispatcher' => 'Dispatcher', 'warehouse' => 'Warehouse or helper',
                    'office' => 'Office and operations', default => $application['role'],
                };
                $interview = JobInterview::query()->firstOrNew(['id' => $row['id']], [
                    'application' => $application,
                    'questions' => json_decode($row['questions'], true, flags: JSON_THROW_ON_ERROR),
                    'answers' => json_decode($row['answers'], true, flags: JSON_THROW_ON_ERROR),
                    'assessment' => $row['assessment'] === null ? null : json_decode($row['assessment'], true, flags: JSON_THROW_ON_ERROR),
                    'decision' => $row['decision'], 'reviewer_note' => $row['reviewer_note'], 'submitted_at' => $row['submitted_at'],
                ]);
                if (! $interview->exists) {
                    $interview->created_at = $row['created_at'];
                    $interview->saveOrFail();
                    $count++;
                }
            }

            return $count;
        }));
    } catch (Throwable $error) {
        $this->error('Interview import failed. Check the file, SQLite support, and the CargoApi migrations.');

        return 1;
    }
    $this->info("Imported {$count} interviews.");

    return 0;
})->purpose('Import applications and transcripts from the former Cargo Interview portal');

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Two of the trip statuses are true only as of a moment on the clock rather
| than of a write somebody made: `scheduled` becomes due, and an ETA passes.
| Nothing in the database raises either event, so these walk the table.
|
| Every minute, because "alert me when it is time" is only as accurate as the
| interval — an hourly sweep would tell a driver about an 8:00 run at 9:00.
| Both are cheap indexed reads and both no-op when there is nothing to do.
|
| In production this needs the one cron entry Laravel's scheduler runs on:
|   * * * * * cd /path/to/CargoApi && php artisan schedule:run >> /dev/null 2>&1
| Locally, `php artisan schedule:work` does the same in the foreground.
|
*/

Schedule::command('cargo:trips-release')->everyMinute()->withoutOverlapping();
Schedule::command('cargo:trips-overdue')->everyFiveMinutes()->withoutOverlapping();

// A run no zone line covered waits unpriced. Once somebody adds the line on
// the Pricing card, this is what prices it — without anybody re-saving the trip.
Schedule::command('cargo:trips-quote')->everyFiveMinutes()->withoutOverlapping();

// Money goes stale on the same clock. Daily rather than by the minute: a due
// date is a date, so nothing can change between one morning and the next.
Schedule::command('cargo:invoices-overdue', ['--scheduled'])->dailyAt('00:05')->withoutOverlapping();
Schedule::command('cargo:payroll-drafts')->dailyAt('12:00')->timezone('Asia/Manila')->withoutOverlapping();

Artisan::command('cargo:billing-reminders', function (ScheduledBillingNotifications $notifications): void {
    $notifications->sendDue();
})->purpose('Notify billing staff of invoices awaiting billing during a cutoff window');

Schedule::command('cargo:billing-reminders')->cron('0 9-23 * * *')->timezone(BillingCutoff::TIMEZONE)->withoutOverlapping();

/*
| The rent on every truck the fleet hires at a flat fee.
|
| Daily. The whole month's rent goes on the books on the month's first run, due
| on its last day, so Payables shows it all month and marks it overdue once the
| month is over. Daily rather than on the 1st so a missed night costs nothing —
| and each run also catches up last month if that was missed.
|
| Safe to run twice: the charge is keyed to the unit and the month, so a second
| pass finds the first one's row and does nothing.
*/
Schedule::command('cargo:truck-rent')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('cargo:scheduled-expenses')->dailyAt('08:00')->timezone('Asia/Manila')->withoutOverlapping();
if (app()->environment('production', 'staging') && config('services.discord.finance_reports')) {
    Schedule::command('cargo:finance-dates --daily-funds')->dailyAt('20:00')->timezone(BillingCutoff::TIMEZONE)->withoutOverlapping();
    Schedule::command('cargo:finance-dates')->cron('0 9-23 * * *')->timezone(BillingCutoff::TIMEZONE)->withoutOverlapping();
}

Artisan::command('cargo:owner-billing-emails', function (): void {
    app(OwnerDocumentEmails::class)->queueStatements(now('Asia/Manila'));
})->purpose('Queue owner statements on their billing date');

Schedule::command('cargo:owner-billing-emails')->hourly()->timezone('Asia/Manila')->withoutOverlapping();

Artisan::command('cargo:owner-trip-reminders', function (OwnerTripPushes $pushes): void {
    $pushes->sendDue();
})->purpose('Send push reminders for upcoming owner trips');

Schedule::command('cargo:owner-trip-reminders')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    MarketingDraft::acrossCompanies()->where('review_status', 'scheduled')->where('publish_at', '<=', now())
        ->select(['id', 'company_id'])->chunkById(100, function ($drafts): void {
            foreach ($drafts as $draft) {
                PublishMarketingDraft::dispatch($draft->company_id, $draft->id);
            }
        });
})->name('marketing-facebook-publication')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    MarketingDraft::acrossCompanies()->where('review_status', 'replacement_queued')
        ->select(['id', 'company_id', 'review_revision'])->chunkById(100, function ($drafts): void {
            foreach ($drafts as $draft) {
                ReviseMarketingDraft::dispatch($draft->company_id, $draft->id, $draft->review_revision, 'replacement_queued');
            }
        });
})->name('marketing-post-now-replacements')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    $drafts = MarketingDraft::acrossCompanies()->where('review_status', 'published')->whereNotNull('facebook_post_id')
        ->where(fn ($query) => $query->whereNull('insights_checked_at')->orWhere('insights_checked_at', '<=', now()->subDay()))
        ->orderBy('insights_checked_at')->orderBy('id')->limit(20)->get(['id', 'company_id']);

    foreach ($drafts as $draft) {
        SyncMarketingInsights::dispatch($draft->company_id, $draft->id);
    }
})->name('marketing-facebook-insights')->everyTenMinutes()->withoutOverlapping();
