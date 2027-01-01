<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Services\CashAdvanceDiscord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->channel = '111111111111111111';
    $this->url = 'https://discord.com/api/v10/channels/'.$this->channel;
    $this->privateChannel = ['type' => 0, 'guild_id' => '123', 'permission_overwrites' => [['id' => '123', 'deny' => '1024']]];
    $this->assistant = app(AssistantService::class);
    $this->assistant->update(['enabled' => true, 'discord_budget_channel_id' => $this->channel, 'discord_token' => 'fake']);
    $this->staff = User::factory()->create(['name' => 'Test Employee', 'role' => 'dispatcher']);
    $this->submit = fn () => $this->actingAs($this->staff)->postJson('/api/v1/me/cash-advances', [
        'amount_cents' => 120000, 'note' => 'allowance @everyone',
    ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
});

it('posts one private mobile cash advance alert when the bot stops polling', function (): void {
    $this->assistant->reportStatus(['state' => 'online']);
    $this->travel(3)->minutes();
    Http::fake([
        $this->url => Http::response($this->privateChannel),
        $this->url.'/messages' => Http::response(['id' => '222222222222222222']),
    ]);
    $id = ($this->submit)();
    app(CashAdvanceDiscord::class)->notifyIfOffline($id);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === $this->url.'/messages'
        && $request['embeds'][0]['fields'][0]['value'] === 'Test Employee'
        && $request['embeds'][0]['fields'][1]['value'] === '₱1,200.00'
        && $request['allowed_mentions']['parse'] === []
        && $request['nonce'] === substr(hash('sha256', "budget:{$this->channel}:{$id}"), 0, 24)
        && $request['enforce_nonce'] === true);
    $this->assertDatabaseHas('payroll_fund_requests', ['id' => $id, 'status' => 'pending',
        'discord_channel_id' => $this->channel, 'discord_message_id' => '222222222222222222']);
});

it('includes decision buttons only for the opted-in private channel', function (): void {
    Http::fake([
        $this->url => Http::response($this->privateChannel),
        $this->url.'/messages' => Http::response(['id' => '222222222222222222']),
    ]);
    $this->assistant->settings()->forceFill(['discord_cash_advance_approval_channel_id' => $this->channel])->save();
    $id = ($this->submit)();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && array_column($request['components'][0]['components'], 'custom_id') === ["cash-advance:$id:approved", "cash-advance:$id:declined"]);
    $this->assistant->update(['discord_budget_channel_id' => '333333333333333333']);
    expect($this->assistant->settings()->allowsChannelCashAdvanceDecisions())->toBeFalse();
});

it('leaves interactive delivery to a healthy bot', function (): void {
    Http::fake();
    $this->assistant->reportStatus(['state' => 'online']);
    $id = ($this->submit)();
    Http::assertNothingSent();
    $this->assertDatabaseHas('payroll_fund_requests', ['id' => $id, 'discord_message_id' => null]);
});

it('keeps the request queued if the destination is unsafe or Discord fails', function (bool $private): void {
    Http::fake([
        $this->url => Http::response($private ? $this->privateChannel : ['type' => 0, 'guild_id' => '123']),
        $this->url.'/messages' => Http::response([], 503),
    ]);
    $id = ($this->submit)();
    Http::assertSentCount($private ? 2 : 1);
    $this->assertDatabaseHas('payroll_fund_requests', ['id' => $id, 'status' => 'pending',
        'discord_channel_id' => null, 'discord_message_id' => null]);
})->with([true, false]);
