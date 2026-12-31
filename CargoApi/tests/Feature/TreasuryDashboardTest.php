<?php

declare(strict_types=1);

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    app(CompanyProvisioner::class)->provision($this->company);
    $this->treasury = User::factory()->create(['role' => 'treasury']);
    $this->dashboard = '/api/v1/finance/treasury-dashboard';
});

it('shows only the current company and requires finance access', function (): void {
    $other = $this->makeCompany('Other company');
    app(CashFlowFunds::class)->post($other->id, 'transfer', 'other', ['checking_balance_cents' => 500], null, subcategory: 'Private');
    $this->actingAs(User::factory()->create(['role' => 'hr-officer']))->getJson($this->dashboard)->assertForbidden();
    $this->actingAs($this->treasury)->getJson($this->dashboard)->assertOk()
        ->assertJsonPath('data.total_cents', 0)->assertJsonCount(3, 'data.accounts')
        ->assertJsonCount(0, 'data.recent')->assertJsonPath('data.history.89.entries', 0)
        ->assertJsonCount(4, 'data.accounts.0.categories')->assertJsonMissing(['name' => 'Private']);
});

it('compares Manila days, carries balances forward and excludes transfers and balance edits from cash flows', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 30)->setTime(16, 30));
    $funds = app(CashFlowFunds::class);
    $id = $this->company->id;
    $this->fundCashFlow(savings: 50000);
    $funds->post($id, 'billing_receipt', 'prior', ['savings_balance_cents' => 5000], null);
    DB::table('company_cash_flow_movements')->where('reference', 'prior')->update(['created_at' => now()->subDays(7)]);
    $funds->post($id, 'billing_receipt', 'current', ['savings_balance_cents' => 10000], null);
    DB::table('company_cash_flow_movements')->where('reference', 'current')->update(['created_at' => now()->subHour()]);
    $funds->transfer($this->treasury, 'move', 'checking', 4000, 'Operational');
    $funds->payFrom($id, 'expense_payment', 'fuel', 'checking', 600, null, 'Operational');
    $funds->post($id, 'balance_edit', 'edit', ['cash_on_hand_cents' => 200], null);

    $this->actingAs($this->treasury)->getJson($this->dashboard)->assertOk()
        ->assertJsonCount(90, 'data.history')
        ->assertJsonPath('data.history.87.balance_cents', 55000)
        ->assertJsonPath('data.history.88.balance_cents', 65000)
        ->assertJsonPath('data.history.89.date', '2026-12-31')
        ->assertJsonPath('data.history.89.balance_cents', 64600)
        ->assertJsonPath('data.history.89.entries', 3)
        ->assertJsonPath('data.periods.0.inflow_cents', 10000)
        ->assertJsonPath('data.periods.0.previous_inflow_cents', 5000)
        ->assertJsonPath('data.periods.0.outflow_cents', 600)
        ->assertJsonPath('data.periods.0.change_cents', 9600)
        ->assertJsonPath('data.periods.1.inflow_cents', 15000)
        ->assertJsonPath('data.recent.2.net_cents', 0)
        ->assertJsonPath('data.recent.2.accounts', ['savings', 'checking'])
        ->assertJsonPath('data.recent.2.amount_cents', 4000);
});

it('counts approved budgets and transfers once, net of payments and reversals', function (): void {
    $this->fundCashFlow(savings: 100000);
    $url = '/api/v1/finance/budget-requisitions';
    $payload = ['title' => 'Fuel', 'purpose' => 'Trip fuel', 'amount_cents' => 30000, 'budget_subcategory' => 'Operational'];
    $this->actingAs($this->treasury)->postJson($url, $payload)->assertCreated();
    $id = $this->postJson($url, $payload)->assertCreated()->json('data.id');
    $manager = User::factory()->create(['role' => 'general-manager']);
    $this->actingAs($manager)->postJson("$url/$id/decision", ['status' => 'approved'])->assertOk();
    DB::table('company_cash_flow_movements')->where('reference', $id)->update(['budget_subcategory' => null]);
    $funds = app(CashFlowFunds::class);
    $funds->transfer($manager, 'transfer', 'checking', 20000, 'Operational');
    $funds->payFrom($manager->company_id, 'expense_payment', 'expense', 'checking', 1501, $manager->id, 'Operational');
    $funds->payFrom($manager->company_id, 'expense_payment', 'void', 'cash_on_hand', 300, $manager->id, 'Operational');
    $funds->reverse($manager->company_id, 'expense_payment', 'void', $manager->id);
    $funds->payFrom($manager->company_id, 'loan_payout', 'loan', 'savings', 500, $manager->id, 'Loans');

    $this->actingAs($this->treasury)->getJson($this->dashboard)->assertOk()
        ->assertJsonPath('data.total_cents', 97999)
        ->assertJsonPath('data.accounts.0.source', 'checking')
        ->assertJsonPath('data.accounts.0.categories.0.funded_cents', 20000)
        ->assertJsonPath('data.accounts.0.categories.0.spent_cents', 1501)
        ->assertJsonPath('data.accounts.0.categories.0.available_cents', 18499)
        ->assertJsonPath('data.accounts.1.categories.0.available_cents', 30000)
        ->assertJsonPath('data.accounts.1.categories.0.spent_cents', 0)
        ->assertJsonPath('data.accounts.2.balance_cents', 49500)
        ->assertJsonPath('data.accounts.2.categories.0.spent_cents', 0)
        ->assertJsonPath('data.accounts.2.categories.1.over_budget_cents', 500);
});

it('keeps historical categories and caps availability after untagged refunds', function (): void {
    $this->fundCashFlow(savings: 5000);
    $funds = app(CashFlowFunds::class);
    $funds->transfer($this->treasury, 'transfer', 'checking', 5000, 'Operational');
    $funds->refundToSavings($this->treasury, 'refund', 'checking', 1000, 1);
    $this->actingAs($this->treasury)->postJson('/api/v1/finance/budget-categories', [
        'source' => 'checking', 'previous' => 'Operational', 'name' => 'Fuel',
    ])->assertOk();
    $this->getJson($this->dashboard)->assertOk()
        ->assertJsonPath('data.accounts.0.shortfall_cents', 1000)
        ->assertJsonPath('data.accounts.0.categories.0.name', 'Fuel')
        ->assertJsonPath('data.accounts.0.categories.0.available_cents', 0)
        ->assertJsonPath('data.accounts.0.categories.4.historical', true)
        ->assertJsonPath('data.accounts.0.categories.4.available_cents', 4000)
        ->assertJsonPath('data.accounts.2.unallocated_cents', 1000);
});
