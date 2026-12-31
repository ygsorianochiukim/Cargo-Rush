<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Services\DailyFundReport;
use App\Domain\Finance\Services\DiscordDailyFunds;
use App\Domain\Finance\Services\DiscordFinanceCalendar;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(CompanyProvisioner::class)->provision($this->company);
    $this->travelTo(Carbon::parse('2026-12-31 07:00', 'Asia/Manila'));
    $this->balance = fn (int $cash, int $savings = 0, int $checking = 0) => DB::table('company_cash_flow_accounts')->updateOrInsert(['company_id' => $this->company->id],
        ['cash_on_hand_cents' => $cash, 'savings_balance_cents' => $savings, 'checking_balance_cents' => $checking]);
    $this->postEntry = fn (string $kind, string $reference, int $cash, string $at = '2026-12-30 04:00:00', int $savings = 0) => DB::table('company_cash_flow_movements')->insert(['kind' => $kind, 'reference' => $reference,
        'company_id' => $this->company->id, 'cash_on_hand_cents' => $cash, 'savings_balance_cents' => $savings, 'created_at' => $at]);
    $this->report = fn () => app(DailyFundReport::class)->forDay($this->company, '2026-12-30');
    $this->render = fn () => implode("\n", app(DiscordDailyFunds::class)->lines(($this->report)()));
});

it('closes the Manila day at midnight and shows cash payments separately from transfers and corrections', function (): void {
    ($this->balance)(100000, 500000, 250000);
    ($this->postEntry)('balance_edit', 'prior', 80000, '2026-12-29 15:59:59');
    ($this->postEntry)('transfer', 'funding', 50000, '2026-12-29 16:00:00', -50000);
    ($this->postEntry)('expense_payment', 'lunch', -10000);
    ($this->postEntry)('expense_payment_reversal', 'old', 10000);
    ($this->postEntry)('balance_edit', 'manual', -5000, '2026-12-30 15:59:59');
    ($this->postEntry)('supplier_payment', 'tomorrow', -25000, '2026-12-30 16:00:00');
    $report = ($this->report)();
    expect($report['opening']['cash_on_hand_cents'])->toBe(80000)
        ->and($report['closing']['cash_on_hand_cents'])->toBe(125000)
        ->and($report['entries'])->toHaveCount(4);
    expect(($this->render)())->toContain('Transfers into cash · +₱500.00', 'Cash payments · −₱100.00',
        'Returns and reversals · +₱100.00', 'Manual adjustments · −₱50.00', 'Remaining cash · **₱1,250.00**',
        'Total company fund · **₱8,750.00**', '12:00 AM', '11:59 PM')->not->toContain('Supplier payment');
});

it('shows cancelled items once without charging them or counting their return as new income', function (): void {
    ($this->balance)(1325148);
    ($this->postEntry)('trip_allowance', 'TRIP-1', -50000);
    ($this->postEntry)('trip_allowance', 'TRIP-2', 50000);
    ($this->postEntry)('expense_payment', 'cancelled', -80000);
    ($this->postEntry)('expense_payment_reversal', 'cancelled', 80000);
    ($this->postEntry)('expense_payment', 'spent', -1203000);
    $text = ($this->render)();
    expect($text)->toContain('Opening balance · ₱25,281.48', 'Cash payments · −₱12,030.00',
        'Remaining cash · **₱13,251.48**', 'Cancelled or reversed · excluded from totals')
        ->not->toContain('Returns and reversals', 'Cash received');
    expect(substr_count($text, '₱800.00'))->toBe(1)->and(substr_count($text, '₱500.00'))->toBe(1);
});

it('includes the paid expense details without mentions and ignores unpaid bills', function (): void {
    ($this->balance)(40000);
    $attrs = ['date' => '2026-12-29', 'amount_cents' => 20000, 'currency' => 'PHP', 'status' => 'active',
        'category_id' => ExpenseCategory::where('key', 'food')->firstOrFail()->id];
    Expense::create([...$attrs, 'note' => 'Unposted charge']);
    $ref = (string) Str::ulid();
    Expense::create([...$attrs, 'note' => "Lunch\n@everyone <@123456>"])->forceFill(['cash_flow_payment_id' => $ref])->save();
    ($this->postEntry)('expense_payment', $ref, -20000);
    expect(($this->render)())->toContain('Lunch', 'Dec 29', '₱200.00')->not->toContain('@', 'Unposted charge');
});

it('flags a negative balance and preserves a quiet day', function (): void {
    ($this->balance)(-15000);
    expect(($this->render)())->toContain('Negative cash balance', '−₱150.00', 'No cash-on-hand movements');
});

it('posts the current Manila day through 8 PM and recovers the same private report', function (): void {
    $this->travelTo(Carbon::parse('2026-12-30 20:00:00', 'Asia/Manila'));
    $channel = '222222222222222222';
    app(AssistantService::class)->update(['enabled' => true, 'discord_finance_actions' => true,
        'discord_budget_channel_id' => $channel, 'discord_token' => 'fake']);
    ($this->balance)(100000);
    ($this->postEntry)('payroll_payment', 'pay', -10000, '2026-12-30 12:00:00');
    ($this->postEntry)('supplier_payment', 'later', -5000, '2026-12-30 12:00:01');
    $path = 'https://discord.com/api/v10/channels/'.$channel;
    $posted = [];
    Http::fake([
        $path => Http::response(['type' => 0, 'guild_id' => '123', 'permission_overwrites' => [['id' => '123', 'deny' => '1024']]]),
        '*/users/@me' => Http::response(['id' => 'bot']),
        '*/channels/3' => Http::response(['guild_id' => 'other']),
        $path.'/messages?*' => function () use (&$posted) {
            return Http::response($posted);
        },
        $path.'/messages' => function (Request $request) use (&$posted) {
            $posted[] = ['id' => '45', 'author' => ['id' => 'bot'], 'embeds' => $request['embeds']];

            return Http::response(['id' => '45']);
        },
    ]);
    $command = 'cargo:finance-dates --daily-funds';
    $this->artisan($command.' --preview')->assertSuccessful();
    Http::assertNothingSent();
    $this->artisan($command)->assertSuccessful();
    $this->artisan($command)->assertSuccessful();
    Cache::forget("daily-funds:{$channel}:2026-12-30:messages");
    $this->artisan($command)->assertSuccessful();
    expect($posted)->toHaveCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request['allowed_mentions']['parse'] === [] && $request['components'] === []
        && str_contains($request['embeds'][0]['title'], '2026-12-30')
        && str_contains($request['embeds'][0]['description'], 'As of 8:00 PM Manila time')
        && str_contains($request['embeds'][0]['description'], 'Remaining cash · **₱1,050.00**')
        && ! str_contains(json_encode($request['embeds']), 'Supplier payment')
        && str_contains($request['embeds'][1]['description'], 'Payroll'));
    expect(fn () => app(DiscordFinanceCalendar::class)->sync('fake', $channel, '3', '2026-12-30', ['Private'], true))
        ->toThrow(RuntimeException::class, 'private Finance approvals channel');
});

describe('manual daily cash reports', function (): void {
    beforeEach(function (): void {
        config(['services.discord.manual_daily_funds' => true]);
        $this->seed(PermissionSeeder::class);
        $admin = User::create(['name' => 'Owner', 'email' => 'owner@test.test',
            'password' => 'password', 'role' => 'administrator']);
        $admin->forceFill(['developer_access' => true])->save();
        $this->actingAs($admin);
        $this->endpoint = '/api/v1/automation/bots/discord/daily-funds';
        $this->channel = '222222222222222222';
        $this->path = 'https://discord.com/api/v10/channels/'.$this->channel;
        app(AssistantService::class)->update(['enabled' => true, 'discord_finance_actions' => true,
            'discord_budget_channel_id' => $this->channel, 'discord_token' => 'fake']);
        ($this->balance)(100000);
        ($this->postEntry)('expense_payment', 'lunch', -10000);
    });

    it('requires a current preview and shares the scheduled post for the same day', function (): void {
        Http::fake([
            $this->path => Http::response(['type' => 0, 'guild_id' => '123', 'name' => 'finance-approvals',
                'permission_overwrites' => [['id' => '123', 'deny' => '1024']]]),
            '*/users/@me' => Http::response(['id' => 'bot']),
            $this->path.'/messages?*' => Http::response([]),
            $this->path.'/messages' => Http::response(['id' => '45']),
            $this->path.'/messages/45' => Http::sequence()->push(['id' => '45'])->push(['code' => 10008], 404)->push(['id' => '45']),
        ]);
        $this->getJson('/api/v1/automation/bots/discord')->assertOk()->assertJsonPath('data.manual_daily_funds', true);
        $this->travelTo(Carbon::parse('2026-12-30 19:00', 'Asia/Manila'));
        $preview = ['action' => 'preview', 'period' => 'today'];
        $send = ['action' => 'send', 'period' => 'today'];
        $this->postJson($this->endpoint, $send)->assertUnprocessable();
        $key = $this->postJson($this->endpoint, $preview)->assertOk()
            ->assertJsonPath('data.channel', 'finance-approvals')->assertJsonPath('data.date', '2026-12-30')
            ->json('data.preview_key');
        ($this->postEntry)('payroll_payment', 'pay', -20000);
        $this->postJson($this->endpoint, [...$send, 'preview_key' => $key])->assertConflict();
        $new = $this->postJson($this->endpoint, $preview)->assertOk()->json('data');
        expect(implode("\n", $new['lines']))->toContain('Payroll', 'Cash payments', '₱300.00');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
        $payload = [...$send, 'preview_key' => $new['preview_key']];
        $this->postJson($this->endpoint, $payload)->assertOk()->assertJsonPath('data.changes', 1)
            ->assertJsonPath('data.message_url', 'https://discord.com/channels/123/'.$this->channel.'/45');
        $this->postJson($this->endpoint, $payload)->assertOk()->assertJsonPath('data.changes', 0);
        expect(Http::recorded(fn (Request $request) => $request->method() !== 'GET'))->toHaveCount(1);
        // Discord now reports the original message was deleted.
        $this->postJson($this->endpoint, $payload)->assertOk()->assertJsonPath('data.changes', 1);
        $this->travelTo(Carbon::parse('2026-12-30 20:00', 'Asia/Manila'));
        $this->artisan('cargo:finance-dates --daily-funds')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/messages/45')
            && str_contains($request['embeds'][0]['description'], 'As of 8:00 PM Manila time'));
    });

    it('labels the partial day and rejects sending to a changed destination', function (): void {
        Http::fake([$this->path => Http::response(['type' => 0, 'guild_id' => '123',
            'permission_overwrites' => [['id' => '123', 'deny' => '1024']]])]);
        $preview = $this->postJson($this->endpoint, ['action' => 'preview', 'period' => 'today'])
            ->assertOk()->assertJsonPath('data.date', '2026-12-31')->json('data');
        expect($preview['lines'][0])->toContain('In progress');
        app(AssistantService::class)->update(['discord_budget_channel_id' => '333333333333333333']);
        $this->postJson($this->endpoint, ['action' => 'send', 'period' => 'today',
            'preview_key' => $preview['preview_key']])->assertConflict();
        Http::assertSentCount(1);
    });

    it('validates the saved recipient, confirms it against the preview and allows clearing it', function (): void {
        config(['mail.default' => 'smtp']);
        $outbox = new ArrayTransport;
        Mail::extend('smtp', fn () => $outbox);
        $settings = '/api/v1/automation/bots/discord';
        $this->putJson($settings, ['daily_funds_email' => 'invalid'])->assertUnprocessable();
        $this->putJson($settings, ['daily_funds_email' => 'one@example.com'])->assertOk()
            ->assertJsonPath('data.daily_funds_email', 'one@example.com')
            ->assertJsonPath('data.daily_funds_email_ready', true);
        Http::fake([
            $this->path => Http::response(['type' => 0, 'guild_id' => '123',
                'permission_overwrites' => [['id' => '123', 'deny' => '1024']]]),
            '*/users/@me' => Http::response(['id' => 'bot']),
            $this->path.'/messages?*' => Http::response([]),
            $this->path.'/messages' => Http::response(['id' => '45']),
            $this->path.'/messages/45' => Http::response(['id' => '45']),
        ]);
        $preview = ['action' => 'preview', 'period' => 'yesterday'];
        $send = ['action' => 'send', 'period' => 'yesterday'];
        $key = $this->postJson($this->endpoint, $preview)->assertOk()
            ->assertJsonPath('data.email', 'one@example.com')->json('data.preview_key');
        $this->putJson($settings, ['daily_funds_email' => 'two@example.com'])->assertOk();
        $this->postJson($this->endpoint, [...$send, 'preview_key' => $key, 'confirm_email' => 'one@example.com'])->assertConflict();
        $key = $this->postJson($this->endpoint, $preview)->assertOk()->json('data.preview_key');
        $this->postJson($this->endpoint, [...$send, 'preview_key' => $key, 'confirm_email' => 'other@example.com'])->assertConflict();
        expect($outbox->messages())->toBeEmpty();
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
        $payload = [...$send, 'preview_key' => $key, 'confirm_email' => 'two@example.com'];
        $this->postJson($this->endpoint, $payload)->assertOk()->assertJsonPath('data.email_status', 'sent')
            ->assertJsonPath('data.discord_failed', false);
        $this->postJson($this->endpoint, $payload)->assertOk()->assertJsonPath('data.email_status', 'already_sent');
        $message = $outbox->messages()->sole()->getOriginalMessage();
        expect($message->getTo()[0]->getAddress())->toBe('two@example.com')
            ->and($message->getSubject())->toContain('Daily cash report', 'December 30, 2026')
            ->and($message->getHtmlBody())->toContain('Remaining cash', '₱1,000.00', 'Expense', '₱100.00')->not->toContain('**');
        $this->putJson($settings, ['daily_funds_email' => null])->assertOk()->assertJsonPath('data.daily_funds_email', null);
        $this->getJson($settings)->assertJsonPath('data.daily_funds_email', null);
    });

    it('emails the 8 PM snapshot once even if Discord is down and never sends a preview', function (): void {
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'Asia/Manila'));
        config(['mail.default' => 'smtp']);
        $outbox = new ArrayTransport;
        Mail::extend('smtp', fn () => $outbox);
        app(AssistantService::class)->update(['daily_funds_email' => 'finance@example.com']);
        Http::fake([$this->path => Http::response([], 503)]);
        $command = 'cargo:finance-dates --daily-funds';
        $this->artisan($command.' --preview')->assertSuccessful();
        expect($outbox->messages())->toBeEmpty();
        $this->artisan($command)->assertFailed();
        $this->artisan($command)->assertFailed();
        $message = $outbox->messages()->sole()->getOriginalMessage();
        expect($message->getTo()[0]->getAddress())->toBe('finance@example.com')
            ->and($message->getHtmlBody())->toContain('As of 8:00 PM Manila time');
    });

    it('keeps Discord working without logging the cash report when mail is unavailable', function (): void {
        config(['mail.default' => 'log']);
        Mail::fake();
        app(AssistantService::class)->update(['daily_funds_email' => 'finance@example.com']);
        Http::fake([
            $this->path => Http::response(['type' => 0, 'guild_id' => '123',
                'permission_overwrites' => [['id' => '123', 'deny' => '1024']]]),
            '*/users/@me' => Http::response(['id' => 'bot']),
            $this->path.'/messages?*' => Http::response([]),
            $this->path.'/messages' => Http::response(['id' => '45']),
        ]);
        $key = $this->postJson($this->endpoint, ['period' => 'today', 'action' => 'preview'])
            ->assertOk()->assertJsonPath('data.email_ready', false)->json('data.preview_key');
        $this->postJson($this->endpoint, ['period' => 'today', 'action' => 'send', 'preview_key' => $key])
            ->assertOk()->assertJsonPath('data.email_status', 'unavailable')->assertJsonPath('data.changes', 1);
        Mail::assertNothingSent();
    });

    it('rejects a public channel and respects the temporary switch and operator permission', function (): void {
        Http::fake([$this->path => Http::response(['type' => 0, 'guild_id' => '123'])]);
        $preview = ['action' => 'preview', 'period' => 'yesterday'];
        $this->postJson($this->endpoint, $preview)->assertStatus(502);
        config(['services.discord.manual_daily_funds' => false]);
        $this->getJson('/api/v1/automation/bots/discord')->assertJsonPath('data.manual_daily_funds', false);
        $this->postJson($this->endpoint, $preview)->assertForbidden();
        config(['services.discord.manual_daily_funds' => true]);
        $other = User::create(['name' => 'Admin', 'email' => 'admin@test.test',
            'password' => 'password', 'role' => 'administrator']);
        $this->actingAs($other)->postJson($this->endpoint, $preview)->assertForbidden();
        Http::assertSentCount(1);
    });
});
