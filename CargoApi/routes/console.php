<?php

use App\Domain\Finance\Services\OwnerDocumentEmails;
use App\Domain\Marketing\Jobs\PublishMarketingDraft;
use App\Domain\Marketing\Jobs\ReviseMarketingDraft;
use App\Domain\Marketing\Jobs\SyncMarketingInsights;
use App\Domain\Marketing\Models\MarketingDraft;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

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

Artisan::command('cargo:owner-billing-emails', function (): void {
    app(OwnerDocumentEmails::class)->queueStatements(now('Asia/Manila'));
})->purpose('Queue owner statements on their billing date');

Schedule::command('cargo:owner-billing-emails')->hourly()->timezone('Asia/Manila')->withoutOverlapping();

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
