<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\Services\TruckRentService;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    app(CompanyProvisioner::class)->provision($this->company);
    $this->finance = User::factory()->create(['role' => 'accountant']);
    $this->assistant = app(AssistantService::class);
    $this->anchor = '111111111111111111';
    $this->channel = '222222222222222222';
    $this->identity = ['channel_id' => $this->channel, 'discord_user_id' => '333333333333333333'];
    $this->assistant->update(['enabled' => true, 'discord_finance_actions' => true, 'discord_finance_channel_id' => $this->anchor]);
    $this->token = $this->assistant->issueToken();
    $this->url = '/api/v1/assistant/finance-actions';
    $this->expense = Expense::create(['category_id' => ExpenseCategory::where('key', 'food')->firstOrFail()->id,
        'date' => now()->subDays(2), 'payee' => 'Cafe', 'amount_cents' => 45000, 'currency' => 'PHP', 'status' => 'pending']);
});

it('binds a separate approvals channel once and requires a paired bot and enabled workflow', function (): void {
    $route = $this->url.'/channel';
    $body = ['finance_channel_id' => $this->anchor, 'channel_id' => $this->channel];
    $this->actingAs($this->finance)->postJson($route, $body)->assertForbidden();
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->postJson($route, [...$body, 'finance_channel_id' => $this->channel])->assertForbidden();
    $this->postJson($route, [...$body, 'channel_id' => $this->anchor])->assertConflict();
    $this->postJson($route, $body)->assertNoContent();
    $this->postJson($route, $body)->assertNoContent();
    $this->postJson($route, [...$body, 'channel_id' => '444444444444444444'])->assertConflict();
    $this->getJson($this->url.'?channel_id='.$this->anchor)->assertForbidden();
    $this->getJson($this->url.'?channel_id='.$this->channel)->assertOk()->assertJsonPath('data.actions.0.amount_cents', 45000);
    $this->assistant->update(['discord_finance_actions' => false]);
    $this->getJson($this->url.'?channel_id='.$this->channel)->assertForbidden();
});

it('binds rental cards to the right bill even if queue order or amounts change', function (): void {
    $this->assistant->update(['discord_budget_channel_id' => $this->channel]);
    $this->finance->forceFill(['discord_budget_user_id' => $this->identity['discord_user_id']])->save();
    $this->fundCashFlow(checking: 100000);
    $vehicle = Vehicle::create(['plate' => 'RENT-1', 'registration_no' => 'R1', 'model' => 'Hino',
        'capacity_kg' => 15000, 'arrangement' => VehicleArrangement::Rented->value,
        'owner_name' => 'Rental owner', 'rent_cents' => 50000]);
    app(TruckRentService::class)->chargeMonth(now());
    $url = $this->url.'?channel_id='.$this->channel;
    $card = $this->withToken($this->token)->getJson($url)->assertOk()->assertJsonCount(1, 'data.truck_cards')
        ->assertJsonPath('data.truck_cards.0.plate', 'RENT-1')->json('data.truck_cards.0');
    $review = [...$this->identity, 'truck_key' => $card['key'], 'version' => $card['version']];
    $rent = Expense::where('vehicle_id', $vehicle->id)->sole();
    $rent->update(['amount_cents' => 49000]);
    $this->postJson($this->url.'/review', $review)->assertConflict();
    $new = $this->getJson($url)->assertJsonPath('data.truck_cards.0.key', $card['key'])->json('data.truck_cards.0');
    $this->expense->update(['date' => now()->addMonths(2)]);
    $token = $this->postJson($this->url.'/review', [...$review, 'version' => $new['version']])->assertOk()
        ->assertJsonPath('data.bill.id', $rent->id)->json('data.token');
    $this->postJson($this->url.'/settle', [...$this->identity, 'token' => $token, 'amount_cents' => 49000,
        'funding_source' => 'checking', 'budget_subcategory' => 'Operational'])->assertOk();
    $this->getJson($url)->assertJsonCount(0, 'data.truck_cards');
    expect($this->expense->refresh()->status->value)->toBe('pending');
});

it('requires a known credit card and a fresh review before recording its payment', function (): void {
    $this->assistant->update(['discord_budget_channel_id' => $this->channel]);
    $this->finance->forceFill(['discord_budget_user_id' => $this->identity['discord_user_id']])->save();
    $this->fundCashFlow(checking: 50000);
    $this->expense->update(['is_credit_card_charge' => true]);
    $review = [...$this->identity, 'index' => 0];
    $this->withToken($this->token)->postJson($this->url.'/review', $review)->assertOk()->assertJsonPath('data.count', 0);
    $card = PaymentSource::create(['name' => 'Fleet Visa', 'kind' => 'credit_card', 'last_four' => '0412']);
    $this->expense->update(['payment_source_id' => $card->id]);
    $token = $this->postJson($this->url.'/review', $review)->assertOk()
        ->assertJsonPath('data.bill.credit_card_label', $card->label())
        ->assertJsonMissingPath('data.bill.credit_card_id')->json('data.token');
    $payment = [...$this->identity, 'funding_source' => 'checking', 'budget_subcategory' => 'Operational',
        'amount_cents' => 45000, 'token' => $token];
    $this->travel(6)->minutes();
    $this->postJson($this->url.'/settle', $payment)->assertConflict();
    $payment['token'] = $this->postJson($this->url.'/review', $review)->assertOk()->json('data.token');
    $this->postJson($this->url.'/settle', $payment)->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', ['checking_balance_cents' => 5000]);
});

it('requires a linked finance account, rechecks the bill and posts one funded settlement', function (): void {
    $this->assistant->update(['discord_budget_channel_id' => $this->channel]);
    $this->fundCashFlow(checking: 50000);
    $dashboard = '/api/v1/finance/treasury-dashboard';
    $this->actingAs($this->finance)->getJson($dashboard)->assertOk()->assertJsonPath('data.actions.0.overdue', 1)
        ->assertJsonPath('data.total_cents', 50000);
    $code = $this->postJson($dashboard.'/discord-link')->assertOk()->json('data.code');
    $this->app['auth']->forgetGuards();
    $review = [...$this->identity, 'index' => 0];
    $this->withToken($this->token)->postJson($this->url.'/review', $review)->assertForbidden();
    $this->postJson('/api/v1/assistant/budget-approvals/link', [...$this->identity, 'code' => $code])->assertNoContent();
    $token = $this->postJson($this->url.'/review', $review)->assertOk()->assertJsonPath('data.bill.name', 'Cafe')->json('data.token');
    $payment = [...$this->identity, 'funding_source' => 'checking', 'budget_subcategory' => 'Operational',
        'amount_cents' => 45000, 'token' => $token];
    $route = $this->url.'/settle';
    $this->postJson($route, [...$payment, 'amount_cents' => 100])->assertConflict();
    $this->postJson($route, [...$payment, 'funding_source' => 'savings'])->assertUnprocessable();
    $this->postJson($route, [...$payment, 'budget_subcategory' => 'Unknown'])->assertUnprocessable();
    $this->postJson($route, [...$payment, 'discord_user_id' => '444444444444444444'])->assertForbidden();
    $this->expense->update(['payee' => 'Another cafe']);
    $this->postJson($route, $payment)->assertConflict();
    $payment['token'] = $this->postJson($this->url.'/review', $review)->assertOk()->json('data.token');
    $this->postJson($route, $payment)->assertOk()->assertJsonPath('data.owner_transfer', false);
    $this->postJson($route, $payment)->assertConflict();
    $this->postJson($this->url.'/review', $review)->assertOk()->assertJsonPath('data.count', 0);
    $this->assertDatabaseHas('company_cash_flow_accounts', ['checking_balance_cents' => 5000]);
    expect(DB::table('company_cash_flow_movements')->where('kind', 'expense_payment')->sole()->recorded_by)->toBe($this->finance->id);
});
