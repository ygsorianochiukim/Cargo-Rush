<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Models\ScheduledExpense;
use App\Domain\Finance\Services\DiscordFinanceCalendar;
use App\Domain\Finance\Services\FinanceCalendar;
use App\Domain\Finance\Services\ScheduledExpenseService;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(CompanyProvisioner::class)->provision($this->company);
    $this->travelTo(Carbon::parse('2026-12-31 09:00', 'Asia/Manila'));
    $this->company->update(['payroll_cutoff_days' => [5, 15, 25], 'payroll_release_lag_days' => 3]);
    $this->report = fn (string $day) => implode("\n", app(FinanceCalendar::class)->lines($this->company, $day));
    $this->channel = '222222222222222222';
    $this->destination = ['type' => 0, 'guild_id' => '123', 'permission_overwrites' => [['id' => '123', 'deny' => '1024']]];
});

it('reports owner and both payroll calendars across the new year, including actual runs and release overrides', function (): void {
    $report = ($this->report)('2026-12-31');
    expect($report)->toContain('Upcoming · 5 Jan 2027', 'Owner cutoff', 'billing 30 Jan 2027',
        'Payroll cutoff', 'Office pay 10 Jan', 'Crew pay 8 Jan');
    $this->company->update(['payroll_pay_dates' => ['2027-01-05' => '2027-01-12']]);
    expect(($this->report)('2027-01-05'))->toContain('Today · 5 Jan 2027', 'Crew pay 12 Jan', 'Office pay 12 Jan');
    $draft = PayRun::create(['reference' => 'PAY-01', 'scope' => 'crew', 'status' => 'draft',
        'period_start' => '2026-12-26', 'period_end' => '2027-01-05', 'pay_date' => '2027-01-11']);
    $crewPlan = 'Crew payroll · planned pay date · no run yet · '.$draft->periodLabel();
    expect(($this->report)('2027-01-12'))->toContain('Overdue · 11 Jan 2027', 'Crew payroll · draft needs review',
        'Office payroll · planned pay date', 'Upcoming · 18 Jan 2027')->not->toContain($crewPlan);
    $draft->update(['status' => 'paid']);
    expect(($this->report)('2027-01-12'))->not->toContain('draft needs review', $crewPlan);
});

it('starts finance reminders with the December 6–15 period even when older payroll is released later', function (): void {
    PayRun::create(['reference' => 'OLD', 'scope' => 'office', 'status' => 'draft',
        'period_start' => '2026-11-26', 'period_end' => '2026-12-05', 'pay_date' => '2026-12-10']);
    PayRun::create(['reference' => 'FIRST', 'scope' => 'crew', 'status' => 'draft',
        'period_start' => '2026-12-06', 'period_end' => '2026-12-15', 'pay_date' => '2026-12-18']);
    expect(($this->report)('2026-12-04'))->not->toContain('26 Nov–5 Dec', 'Office payroll', 'Crew payroll');
    expect(($this->report)('2026-12-15'))->toContain('Owner cutoff · 6–15 Dec 2026', 'Payroll cutoff · 6–15 Dec 2026',
        'Crew payroll · draft needs review · 6–15 Dec 2026')->not->toContain('26 Nov–5 Dec', 'Office payroll · draft needs review');
    expect(PayRun::count())->toBe(2);
});

it('shows a recurring bill once before and after it is posted, dropping paid and paused bills', function (): void {
    $data = ['category_id' => ExpenseCategory::where('key', 'food')->firstOrFail()->id, 'name' => 'Power @everyone',
        'amount_cents' => 42000, 'interval_months' => 1, 'next_due_on' => '2027-01-07', 'due_day' => 7];
    ScheduledExpense::create([...$data, 'active' => false, 'name' => 'Paused']);
    ScheduledExpense::create($data);
    $first = ($this->report)('2026-12-31');
    expect($first)->toContain('Upcoming · 7 Jan 2027', 'Scheduled bill · Power', 'PHP 420.00', 'awaiting posting')
        ->not->toContain('@everyone', 'Paused');
    expect(Expense::count())->toBe(0);
    $this->travelTo(Carbon::parse('2027-01-04 09:00', 'Asia/Manila'));
    app(ScheduledExpenseService::class)->run();
    $onDue = ($this->report)('2027-01-07');
    expect(substr_count($onDue, 'Scheduled bill'))->toBe(1);
    expect($onDue)->toContain('Today · 7 Jan 2027')->not->toContain('awaiting posting');
    expect(($this->report)('2027-01-08'))->toContain('Overdue · 7 Jan 2027');
    Expense::sole()->update(['status' => 'active']);
    expect(($this->report)('2027-01-08'))->not->toContain('Scheduled bill');
});

it('sends one private daily report and edits it on changes, even after losing the local cache', function (): void {
    $settings = app(AssistantService::class);
    $settings->update(['enabled' => true, 'discord_finance_actions' => true, 'discord_budget_channel_id' => $this->channel,
        'discord_token' => 'fake']);
    $path = 'https://discord.com/api/v10/channels/'.$this->channel;
    Http::fake([
        $path => Http::response($this->destination),
        '*/users/@me' => Http::response(['id' => 'bot']),
        $path.'/messages?*' => Http::sequence()->push([])->push([['id' => '45', 'author' => ['id' => 'bot'],
            'embeds' => [['footer' => ['text' => 'Cargo Rush · Manila · 2026-12-31 · 1'], 'description' => 'Old']]]]),
        $path.'/messages' => Http::response(['id' => '45']),
        $path.'/messages/45' => Http::response(['id' => '45']),
    ]);
    $this->artisan('cargo:finance-dates --preview')->assertSuccessful();
    Http::assertNothingSent();
    $this->artisan('cargo:finance-dates')->assertSuccessful();
    $this->artisan('cargo:finance-dates')->assertSuccessful();
    Cache::forget("finance-calendar:{$this->channel}:2026-12-31:messages");
    $this->artisan('cargo:finance-dates')->assertSuccessful();
    expect(Http::recorded(fn (Request $r) => $r->method() === 'POST'))->toHaveCount(1);
    expect(Http::recorded(fn (Request $r) => $r->method() === 'PATCH'))->toHaveCount(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['allowed_mentions']['parse'] === []
        && $r['components'][0]['components'][0]['custom_id'] === 'payroll:page:0'
        && str_contains($r['embeds'][0]['description'], 'Payroll cutoff'));
});

it('refuses public destinations and channels on a different server', function (): void {
    Http::fake([
        '*/channels/1' => Http::response([...$this->destination, 'permission_overwrites' => []]),
        '*/channels/2' => Http::response($this->destination),
        '*/channels/3' => Http::response(['guild_id' => 'other']),
    ]);
    foreach (['1', '2'] as $channel) {
        expect(fn () => app(DiscordFinanceCalendar::class)->sync('fake', $channel, '3', '2026-12-31', ['Private']))
            ->toThrow(RuntimeException::class, 'private Finance');
    }
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});
