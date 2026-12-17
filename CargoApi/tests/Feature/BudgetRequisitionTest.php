<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    app(CompanyProvisioner::class)->provision($this->company);
    $this->treasury = User::factory()->create(['name' => 'Treasury Officer', 'role' => 'treasury']);
    $this->manager = User::factory()->create(['name' => 'General Manager', 'role' => 'general-manager']);
    $this->ceo = User::factory()->create(['name' => 'Chief Executive', 'role' => 'ceo']);
    $this->url = '/api/v1/finance/budget-requisitions';
    $this->requestData = [
        'title' => 'Fleet fuel',
        'purpose' => 'Fuel for next week’s dispatches',
        'amount_cents' => 150025,
        'needed_on' => '2026-12-22',
    ];
});

it('lets treasury request a budget and see the manager’s recorded decision', function (): void {
    $this->actingAs($this->treasury)->getJson('/api/v1/navigation')
        ->assertOk()->assertJsonFragment(['route' => '/budget-requisitions'])
        ->assertJsonMissing(['route' => '/budget-approvals']);
    $id = $this->postJson($this->url, [...$this->requestData, 'status' => 'approved', 'requested_by' => $this->manager->id])
        ->assertCreated()->assertJsonPath('data.amount_cents', 150025)
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.requested_by', $this->treasury->id)
        ->assertJsonPath('data.needed_on', '2026-12-22')->json('data.id');
    $decisionUrl = "{$this->url}/{$id}/decision";

    $this->getJson("{$this->url}/approvals")->assertForbidden();
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertForbidden();

    $anotherTreasuryUser = User::factory()->create(['role' => 'treasury']);
    $this->actingAs($anotherTreasuryUser)->getJson($this->url)->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->manager)->getJson("{$this->url}/approvals?status=pending")
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
    $this->postJson($decisionUrl, ['status' => 'approved', 'note' => 'Include in next week’s budget.'])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewer_name', $this->manager->name)
        ->assertJsonPath('data.decision_note', 'Include in next week’s budget.');
    $this->actingAs($this->ceo)->postJson($decisionUrl, ['status' => 'declined'])->assertConflict();
    $this->getJson("{$this->url}/approvals?status=pending")->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->treasury)->getJson("{$this->url}?status=approved")
        ->assertOk()->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.reviewer_name', $this->manager->name);
    $this->assertDatabaseHas('budget_requisitions', ['id' => $id, 'decided_by' => $this->manager->id, 'status' => 'approved']);
});

it('moves Savings to the requested destination once an approver decides the transfer', function (string $destination): void {
    $opening = ['savings_balance_cents' => 120_000, 'checking_balance_cents' => 5_000, 'cash_on_hand_cents' => 1_200];
    DB::table('company_cash_flow_accounts')->insert(['company_id' => $this->company->id, ...$opening]);
    $input = [...$this->requestData, 'amount_cents' => 20_000, 'transfer_destination' => $destination, 'status' => 'approved'];
    $viewerRole = Role::create(['key' => 'finance-reader', 'name' => 'Finance reader', 'status' => 'active']);
    $viewerRole->permissions()->attach(Permission::query()->where('key', 'finance.view')->sole());
    $viewer = User::factory()->create(['role' => $viewerRole->key]);
    $this->actingAs($viewer)->postJson($this->url, $input)->assertForbidden();

    $id = $this->actingAs($this->treasury)->postJson($this->url, $input)->assertCreated()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.transfer_destination', $destination)->json('data.id');
    $url = "$this->url/$id";
    $this->postJson($url.'/decision', ['status' => 'approved'])->assertForbidden();
    $this->assertDatabaseHas('company_cash_flow_accounts', ['company_id' => $this->company->id, ...$opening]);
    $this->assertDatabaseMissing('company_cash_flow_movements', ['reference' => $id]);

    $this->manager->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $this->actingAs($this->manager)->getJson($this->url.'/approvals?status=pending')->assertOk()
        ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.transfer_destination', $destination);
    $this->postJson($url.'/decision', ['status' => 'approved'])->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.funding_source', 'savings');
    $this->postJson($url.'/decision', ['status' => 'approved'])->assertConflict();

    $checking = $destination === 'checking' ? 20_000 : 0;
    $cash = $destination === 'cash_on_hand' ? 20_000 : 0;
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        'company_id' => $this->company->id, 'savings_balance_cents' => 100_000,
        'checking_balance_cents' => 5_000 + $checking, 'cash_on_hand_cents' => 1_200 + $cash,
    ]);
    $this->getJson('/api/v1/shareholders/cash-flow/history?type=transfer')->assertOk()
        ->assertJsonCount(1, 'data.entries')->assertJsonPath('data.entries.0.kind', 'transfer')
        ->assertJsonPath('data.entries.0.approver_name', $this->manager->name)
        ->assertJsonPath('data.entries.0.savings_change_cents', -20_000)
        ->assertJsonPath('data.entries.0.checking_change_cents', $checking)
        ->assertJsonPath('data.entries.0.cash_on_hand_change_cents', $cash)
        ->assertJsonPath('data.entries.0.company_fund_after_cents', 126_200)
        ->assertJsonMissingPath('data.entries.0.recorded_by');
    $this->assertDatabaseHas('company_cash_flow_movements', ['reference' => $id, 'recorded_by' => $this->manager->id]);
    $this->assertDatabaseHas('shareholder_resolutions', ['kind' => 'cash_account', 'title' => 'Cash Flow funds transferred']);

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()->assertJsonPath('data.0.can_disburse', false);
    $this->postJson($url.'/disburse', ['funding_source' => 'savings', 'payment_reference' => 'duplicate'])->assertForbidden();
    $this->postJson($url.'/cancel-disbursement')->assertForbidden();
})->with(['checking', 'cash_on_hand']);

it('keeps an unfunded transfer pending and allows a rejected transfer to be revised', function (): void {
    $opening = ['savings_balance_cents' => 1000, 'checking_balance_cents' => 0, 'cash_on_hand_cents' => 0];
    DB::table('company_cash_flow_accounts')->insert(['company_id' => $this->company->id, ...$opening]);
    $input = [...$this->requestData, 'transfer_destination' => 'checking'];
    $id = $this->actingAs($this->treasury)->postJson($this->url, $input)->assertCreated()->json('data.id');
    $url = "$this->url/$id";

    $this->actingAs($this->manager)->postJson($url.'/decision', ['status' => 'approved'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $this->assertDatabaseHas('budget_requisitions', ['id' => $id, 'status' => 'pending', 'decided_by' => null, 'funding_source' => null]);
    $this->postJson($url.'/decision', ['status' => 'declined'])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', ['company_id' => $this->company->id, ...$opening]);
    $this->assertDatabaseMissing('company_cash_flow_movements', ['reference' => $id]);

    $revised = [...$this->requestData, 'amount_cents' => 1000];
    $this->actingAs($this->treasury)->postJson($url.'/reapply', [...$revised, 'transfer_destination' => 'cash_on_hand'])
        ->assertUnprocessable()->assertJsonValidationErrors('transfer_destination');
    $this->postJson($url.'/reapply', $revised)->assertCreated()->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.transfer_destination', 'checking')->assertJsonPath('data.reapplied_from_id', $id);
});

it('lets a CEO decline requests but blocks self-review and cross-company decisions', function (): void {
    $id = $this->actingAs($this->manager)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
    $decisionUrl = "{$this->url}/{$id}/decision";
    $this->getJson("{$this->url}/approvals?status=pending")->assertOk()
        ->assertJsonPath('data.0.can_approve', false)->assertJsonPath('data.0.can_decline', false);
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertForbidden();

    $other = $this->makeCompany('Other Budget Company');
    app(CompanyProvisioner::class)->provision($other);
    $otherCeo = $this->asCompany($other, fn () => User::factory()->create(['role' => 'ceo']));
    $this->actingAs($otherCeo)->getJson("{$this->url}/approvals")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertNotFound();

    $this->actingAs($this->ceo)->getJson('/api/v1/navigation')
        ->assertOk()->assertJsonFragment(['route' => '/budget-approvals'])
        ->assertJsonMissing(['route' => '/budget-requisitions']);
    $this->postJson($decisionUrl, ['status' => 'pending'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->postJson($decisionUrl, ['status' => 'declined', 'note' => 'Revise the fuel estimate.'])
        ->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.reviewer_name', $this->ceo->name);
    $this->actingAs($this->manager)->getJson($this->url)
        ->assertOk()->assertJsonPath('data.0.decision_note', 'Revise the fuel estimate.');
});

it('preserves a rejection and allows the requester to submit one revised request', function (): void {
    $id = $this->actingAs($this->treasury)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
    $url = "{$this->url}/{$id}";
    $revised = ['title' => 'Revised fuel budget', 'purpose' => 'Fuel for two dispatches', 'amount_cents' => 95000, 'needed_on' => null];

    $this->postJson($url.'/reapply', $revised)->assertConflict();
    $this->actingAs($this->manager)->postJson($url.'/decision', ['status' => 'declined', 'note' => 'Reduce the estimate.'])->assertOk();
    $this->postJson($url.'/reapply', $revised)->assertForbidden();

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()->assertJsonPath('data.0.can_reapply', true);
    $this->postJson($url.'/reapply', $revised)->assertCreated()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.reapplied_from_id', $id)
        ->assertJsonPath('data.title', $revised['title'])->assertJsonPath('data.amount_cents', 95000)
        ->assertJsonPath('data.purpose', $revised['purpose'])->assertJsonPath('data.needed_on', null);
    $this->postJson($url.'/reapply', $revised)->assertConflict();
    $this->getJson($this->url.'?status=declined')->assertOk()
        ->assertJsonPath('data.0.amount_cents', 150025)->assertJsonPath('data.0.decision_note', 'Reduce the estimate.')
        ->assertJsonPath('data.0.can_reapply', false);
});

it('moves approved budgets to cash on hand and deducts them when paid', function (): void {
    $payment = ['payment_reference' => 'CHQ-204', 'funding_source' => 'linked_bank'];
    $cashReport = '/api/v1/shareholders/cash-report';
    $bank = PaymentSource::create(['name' => 'Operating bank', 'kind' => 'bank', 'status' => 'active']);
    $this->manager->forceFill(['portal_access' => ['shareholders' => true]])->save();
    DB::table('company_cash_flow_accounts')->insert([
        'company_id' => $this->company->getKey(),
        'payment_source_id' => $bank->getKey(),
        'remaining_balance_cents' => 500000,
        'cash_on_hand_cents' => 10000,
        'checking_balance_cents' => 125000,
        'savings_balance_cents' => 1000000,
        'balance_recorded_at' => now(),
    ]);

    $this->actingAs($this->treasury);
    $urls = [];
    foreach (['paid', 'cancelled', 'contributions', 'income'] as $key) {
        $id = $this->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
        $urls[$key] = "{$this->url}/{$id}";
    }
    $this->postJson($urls['paid'].'/disburse', $payment)->assertConflict();

    $this->actingAs($this->manager);
    foreach ($urls as $url) {
        $this->postJson($url.'/decision', ['status' => 'approved'])->assertOk()->assertJsonPath('data.funding_source', 'cash_on_hand');
    }
    $this->postJson($urls['paid'].'/decision', ['status' => 'approved'])->assertConflict();
    $this->getJson($cashReport)->assertOk()
        ->assertJsonPath('data.cash_flow_account.savings_balance_cents', 399900)
        ->assertJsonPath('data.cash_flow_account.cash_on_hand_cents', 610100)
        ->assertJsonPath('data.cash_flow_account.company_fund_cents', 1135000);
    $this->postJson($urls['paid'].'/disburse', $payment)->assertForbidden();

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()->assertJsonPath('data.0.can_disburse', true);
    $this->postJson($urls['paid'].'/disburse', ['funding_source' => 'linked_bank'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
    $this->postJson($urls['cancelled'].'/cancel-disbursement')->assertOk()
        ->assertJsonPath('data.can_disburse', false)->assertJsonPath('data.disbursed_at', null);
    $this->postJson($urls['cancelled'].'/disburse', $payment)->assertConflict();
    $this->postJson($urls['cancelled'].'/cancel-disbursement')->assertConflict();

    $this->actingAs($this->manager)->getJson($cashReport)->assertOk()
        ->assertJsonCount(0, 'data.budget_disbursements')
        ->assertJsonPath('data.cash_flow_account.savings_balance_cents', 549925)
        ->assertJsonPath('data.cash_flow_account.cash_on_hand_cents', 460075)
        ->assertJsonPath('data.cash_flow_account.company_fund_cents', 1135000);

    $this->actingAs($this->treasury)->postJson($urls['paid'].'/disburse', $payment)->assertOk()
        ->assertJsonPath('data.payment_reference', 'CHQ-204')->assertJsonPath('data.can_disburse', false)
        ->assertJsonPath('data.funding_source', 'cash_on_hand');
    $this->postJson($urls['paid'].'/disburse', $payment)->assertConflict();
    $this->postJson($urls['paid'].'/cancel-disbursement')->assertConflict();
    foreach (['contributions' => 'shareholder_funds', 'income' => 'net_income'] as $key => $source) {
        $this->postJson($urls[$key].'/disburse', ['payment_reference' => $key, 'funding_source' => $source])->assertOk();
    }
    $outflows = $this->actingAs($this->manager)->getJson($cashReport)->assertOk()
        ->assertJsonCount(1, 'data.budget_disbursements')
        ->assertJsonPath('data.cash_flow_account.cash_on_hand_cents', 10000)
        ->assertJsonPath('data.cash_flow_account.checking_balance_cents', 125000)
        ->assertJsonPath('data.cash_flow_account.savings_balance_cents', 549925)
        ->assertJsonPath('data.cash_flow_account.company_fund_cents', 684925)
        ->json('data.budget_disbursements');
    expect(array_column($outflows, 'amount_cents', 'source'))
        ->toMatchArray(['cash_on_hand' => 450075]);

    $this->getJson('/api/v1/shareholders/cash-flow/history?type=budget')->assertOk()
        ->assertJsonCount(8, 'data.entries')
        ->assertJsonPath('data.entries.0.kind', 'budget_paid')
        ->assertJsonPath('data.entries.0.approver_name', $this->manager->name)
        ->assertJsonPath('data.entries.0.settled_amount_cents', 150025)
        ->assertJsonPath('data.entries.0.savings_change_cents', 0)
        ->assertJsonPath('data.entries.0.cash_on_hand_change_cents', -150025)
        ->assertJsonPath('data.entries.0.company_fund_after_cents', 684925)
        ->assertJsonPath('data.entries.3.kind', 'budget_approval_reversal')
        ->assertJsonPath('data.entries.3.approver_name', $this->manager->name)
        ->assertJsonPath('data.entries.3.cash_on_hand_change_cents', -150025)
        ->assertJsonPath('data.entries.3.savings_change_cents', 150025)
        ->assertJsonPath('data.entries.4.kind', 'budget_approval')
        ->assertJsonPath('data.entries.4.approver_name', $this->manager->name)
        ->assertJsonPath('data.entries.4.cash_on_hand_change_cents', 150025)
        ->assertJsonPath('data.entries.4.savings_change_cents', -150025);
});

it('preserves payouts and cancellations for budgets previously charged directly to savings', function (): void {
    $funds = app(CashFlowFunds::class);
    $company = $this->company->id;
    DB::table('company_cash_flow_accounts')->insert([
        'company_id' => $company, 'cash_on_hand_cents' => 5000, 'savings_balance_cents' => 500000,
    ]);
    $this->actingAs($this->treasury);
    $ids = [];
    foreach (['paid', 'cancelled'] as $outcome) {
        $ids[$outcome] = $id = $this->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
        BudgetRequisition::query()->whereKey($id)->update(['status' => 'approved', 'funding_source' => 'savings']);
        $funds->post($company, 'budget_approval', $id, ['savings_balance_cents' => -150025], $this->manager->id);
    }

    $this->postJson("{$this->url}/{$ids['paid']}/disburse", ['funding_source' => 'savings', 'payment_reference' => 'PREVIOUS'])
        ->assertOk()->assertJsonPath('data.funding_source', 'savings');
    $this->postJson("{$this->url}/{$ids['cancelled']}/cancel-disbursement")->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        'company_id' => $company, 'cash_on_hand_cents' => 5000, 'savings_balance_cents' => 349975,
    ]);
});

it('validates the amount and date and grants no approval through the administrator wildcard', function (): void {
    $this->actingAs($this->treasury)->postJson($this->url, [...$this->requestData, 'amount_cents' => 0, 'needed_on' => 'soon'])
        ->assertUnprocessable()->assertJsonValidationErrors(['amount_cents', 'needed_on']);
    $this->actingAs(User::factory()->create(['role' => 'administrator']))
        ->getJson("{$this->url}/approvals")->assertForbidden();
    expect(BudgetRequisition::query()->count())->toBe(0);
});

it('lets a developer see the approvals menu and decide a budget request', function (): void {
    $role = Role::query()->create(['key' => 'developer', 'name' => 'Developer']);
    $role->permissions()->attach(Permission::query()->where('key', Permission::DEVELOPER_ACCESS)->sole());
    $developer = User::factory()->create(['role' => 'developer']);
    $id = $this->actingAs($this->treasury)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');

    $this->actingAs($developer)->getJson('/api/v1/navigation')->assertOk()
        ->assertJsonFragment(['route' => '/budget-approvals'])
        ->assertJsonMissing(['route' => '/budget-requisitions']);
    $this->getJson("{$this->url}/approvals?status=pending")->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson("{$this->url}/{$id}/decision", ['status' => 'approved'])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewer_name', $developer->name);
});

it('lets an officer in charge see the approvals menu and decide a budget request', function (): void {
    $officer = User::factory()->create(['role' => 'oic']);
    $id = $this->actingAs($this->treasury)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');

    $this->actingAs($officer)->getJson('/api/v1/navigation')->assertOk()
        ->assertJsonFragment(['route' => '/budget-approvals']);
    $this->getJson("{$this->url}/approvals?status=pending")->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson("{$this->url}/{$id}/decision", ['status' => 'approved'])
        ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewer_name', $officer->name);
});

it('updates existing officer and general manager roles while adding OIC where needed', function (): void {
    $approve = Permission::query()->where('key', Permission::BUDGET_APPROVE)->sole();
    $viewFinance = Permission::query()->where('key', 'finance.view')->sole();
    Role::query()->where('key', 'oic')->sole()->forceDelete();
    $role = Role::query()->create(['key' => 'officer-in-charge', 'name' => 'Officer in Charge']);
    $role->permissions()->attach($viewFinance);
    $this->manager->roleRecord->permissions()->detach($approve);
    $other = $this->makeCompany('Company without an OIC role');

    $migration = require database_path('migrations/2026_12_17_000500_grant_oic_budget_approval.php');
    $migration->up();

    expect($role->fresh()->permissionKeys())->toEqualCanonicalizing(['finance.view', Permission::BUDGET_APPROVE])
        ->and(Role::query()->where('key', 'oic')->exists())->toBeFalse()
        ->and($this->manager->fresh()->hasPermission(Permission::BUDGET_APPROVE))->toBeTrue()
        ->and($this->asCompany($other, fn () => Role::query()->where('key', 'oic')->sole()->permissionKeys()))
        ->toBe([Permission::BUDGET_APPROVE]);
});

it('lets an OIC approve their own pending request and records the reviewer', function (): void {
    $id = $this->actingAs($this->treasury)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
    $this->treasury->update(['role' => 'oic']);
    $this->actingAs($this->treasury->fresh())->getJson("{$this->url}/approvals?status=pending")
        ->assertOk()->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.can_approve', true)->assertJsonPath('data.0.can_decline', false);

    $decisionUrl = "{$this->url}/{$id}/decision";
    $this->postJson($decisionUrl, ['status' => 'declined'])->assertForbidden();
    $this->postJson($decisionUrl, ['status' => 'approved', 'note' => 'Approved for operations.'])
        ->assertOk()->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.reviewer_name', $this->treasury->name)
        ->assertJsonPath('data.can_approve', false);
    $this->assertDatabaseHas('budget_requisitions', [
        'id' => $id,
        'requested_by' => $this->treasury->id,
        'decided_by' => $this->treasury->id,
        'decision_note' => 'Approved for operations.',
    ]);
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertConflict();
});

it('lets an administrator self-approve after linking their active OIC employee record', function (?string $positionKey): void {
    $administrator = User::factory()->create(['role' => 'administrator', 'developer_access' => true]);
    $position = $positionKey === null ? null : Position::query()->create(['key' => $positionKey, 'name' => 'OIC']);
    $employee = Employee::query()->create([
        'employee_no' => 'EMP-OIC',
        'first_name' => 'Office',
        'last_name' => 'Lead',
        'position' => 'OIC',
        'position_id' => $position?->id,
        'status' => 'active',
        'email' => $administrator->email,
        'contact' => '09171234567',
        'hired_on' => today(),
    ]);

    $id = $this->actingAs($administrator)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
    $decisionUrl = "{$this->url}/{$id}/decision";
    $approvalsUrl = "{$this->url}/approvals?status=pending";
    $this->getJson($approvalsUrl)->assertOk()
        ->assertJsonPath('data.0.can_approve', false)->assertJsonPath('data.0.can_link_employee', true);
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertForbidden();

    $this->postJson('/api/v1/me/employee-link')->assertOk()
        ->assertJsonPath('data.id', $administrator->id)->assertJsonPath('data.role', 'administrator');
    expect($employee->fresh()->user_id)->toBe($administrator->id);

    $employee->update(['status' => 'inactive']);
    $this->actingAs($administrator->fresh())->getJson($approvalsUrl)->assertOk()
        ->assertJsonPath('data.0.can_approve', false)->assertJsonPath('data.0.can_link_employee', false);
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertForbidden();

    $employee->update(['status' => 'active']);
    $this->actingAs($administrator->fresh())->getJson($approvalsUrl)->assertOk()
        ->assertJsonPath('data.0.can_approve', true)->assertJsonPath('data.0.can_link_employee', false);
    $this->postJson($decisionUrl, ['status' => 'approved'])->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.reviewer_name', $administrator->name);
})->with(['configured OIC position' => ['duty-officer'], 'legacy OIC title' => [null]]);

it('adds approval access for existing executive roles when the migration runs', function (): void {
    Role::query()->create(['key' => 'chief-executive-officer', 'name' => 'Chief Executive Officer']);
    $executive = User::factory()->create(['role' => 'chief-executive-officer']);
    expect($executive->hasPermission(Permission::BUDGET_APPROVE))->toBeFalse();

    $migration = require database_path('migrations/2026_12_17_000300_create_budget_requisitions.php');
    $migration->down();
    $migration->up();

    expect($executive->fresh()->hasPermission(Permission::BUDGET_APPROVE))->toBeTrue()
        ->and($this->manager->fresh()->hasPermission(Permission::BUDGET_APPROVE))->toBeTrue()
        ->and($this->treasury->fresh()->hasPermission(Permission::BUDGET_APPROVE))->toBeFalse();
});

it('posts a request card to the selected channel and records a linked Discord approver only once', function (string $decision, ?string $destination): void {
    $channel = '111111111111111111';
    $message = '222222222222222222';
    $discordUser = '333333333333333333';
    $assistant = app(AssistantService::class);
    $assistant->update(['enabled' => true, 'discord_budget_channel_id' => $channel]);
    $token = $assistant->issueToken();
    $botUrl = '/api/v1/assistant/budget-approvals';
    $list = $botUrl.'?channel_id='.$channel;
    $identity = ['channel_id' => $channel, 'message_id' => $message];

    if ($destination !== null) {
        DB::table('company_cash_flow_accounts')->insert(['company_id' => $this->company->id, 'savings_balance_cents' => 200_000]);
    }
    $id = $this->actingAs($this->treasury)->postJson($this->url, [...$this->requestData, 'transfer_destination' => $destination])
        ->assertCreated()->json('data.id');
    $this->postJson($this->url.'/discord-link')->assertForbidden();
    $this->actingAs($this->manager)->getJson($list)->assertForbidden();
    $code = $this->postJson($this->url.'/discord-link')->assertOk()->json('data.code');
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson($botUrl.'?channel_id='.$message)->assertForbidden();
    $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.message_id', null)
        ->assertJsonPath('data.0.transfer_destination', $destination);
    $card = "$botUrl/$id";
    $this->postJson($card.'/delivered', $identity)->assertNoContent();
    $this->postJson($card.'/delivered', $identity)->assertNoContent();
    $this->postJson($card.'/delivered', [...$identity, 'message_id' => $discordUser])->assertConflict();
    $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');

    $input = [...$identity, 'discord_user_id' => $discordUser, 'status' => $decision];
    $this->postJson($card.'/decision', $input)->assertForbidden();
    $link = ['channel_id' => $channel, 'discord_user_id' => $discordUser, 'code' => $code];
    $this->postJson($botUrl.'/link', $link)->assertNoContent();
    $this->postJson($botUrl.'/link', $link)->assertUnprocessable();
    $this->postJson($card.'/decision', [...$input, 'message_id' => $discordUser])->assertNotFound();
    $this->postJson($card.'/decision', $input)->assertOk()
        ->assertJsonPath('data.status', $decision)->assertJsonPath('data.reviewer_name', $this->manager->name)
        ->assertJsonPath('data.transfer_destination', $destination);
    $this->postJson($card.'/decision', $input)->assertConflict();
    $this->getJson($list)->assertOk()->assertJsonPath('data.0.message_id', $message);
    $this->postJson($card.'/resolved', $identity)->assertNoContent();
    $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()
        ->assertJsonPath('data.0.status', $decision)->assertJsonPath('data.0.discord_posted', true)
        ->assertJsonPath('data.0.can_disburse', $decision === 'approved' && $destination === null)
        ->assertJsonPath('data.0.can_reapply', $decision === 'declined');
    $this->assertDatabaseHas('budget_requisitions', ['id' => $id, 'status' => $decision, 'decided_by' => $this->manager->id]);
    if ($destination === 'checking') {
        $this->assertDatabaseHas('company_cash_flow_movements', [
            'kind' => 'transfer', 'reference' => $id, 'recorded_by' => $this->manager->id,
            'savings_balance_cents' => -150025, 'checking_balance_cents' => 150025,
            'company_fund_after_cents' => 200_000,
        ]);
    }
})->with([
    'approved budget' => ['approved', null],
    'declined budget' => ['declined', null],
    'approved transfer' => ['approved', 'checking'],
]);
