<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Assistant\Services\AssistantService;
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

it('records cash only once for an approved payout and leaves cash untouched when cancelled', function (): void {
    $payment = ['payment_reference' => 'CHQ-204', 'funding_source' => 'linked_bank'];
    $cashReport = '/api/v1/shareholders/cash-report';
    $bank = PaymentSource::create(['name' => 'Operating bank', 'kind' => 'bank', 'status' => 'active']);
    $this->manager->forceFill(['portal_access' => ['shareholders' => true]])->save();

    $this->actingAs($this->treasury);
    $urls = [];
    foreach (['paid', 'cancelled', 'contributions', 'income'] as $key) {
        $id = $this->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
        $urls[$key] = "{$this->url}/{$id}";
    }
    $this->postJson($urls['paid'].'/disburse', $payment)->assertConflict();

    $this->actingAs($this->manager);
    foreach ($urls as $url) {
        $this->postJson($url.'/decision', ['status' => 'approved'])->assertOk();
    }
    $this->postJson($urls['paid'].'/disburse', $payment)->assertForbidden();

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()->assertJsonPath('data.0.can_disburse', true);
    $this->postJson($urls['paid'].'/disburse', ['funding_source' => 'linked_bank'])
        ->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
    $this->postJson($urls['paid'].'/disburse', $payment)->assertUnprocessable()->assertJsonValidationErrors('funding_source');
    DB::table('company_cash_flow_accounts')->insert([
        'company_id' => $this->company->getKey(),
        'payment_source_id' => $bank->getKey(),
        'remaining_balance_cents' => 500000,
        'balance_recorded_at' => now(),
    ]);
    $this->postJson($urls['cancelled'].'/cancel-disbursement')->assertOk()
        ->assertJsonPath('data.can_disburse', false)->assertJsonPath('data.disbursed_at', null);
    $this->postJson($urls['cancelled'].'/disburse', $payment)->assertConflict();

    $this->actingAs($this->manager)->getJson($cashReport)->assertOk()
        ->assertJsonCount(0, 'data.budget_disbursements')->assertJsonPath('data.cash_flow_account.remaining_balance_cents', 500000);

    $this->actingAs($this->treasury)->postJson($urls['paid'].'/disburse', $payment)->assertOk()
        ->assertJsonPath('data.payment_reference', 'CHQ-204')->assertJsonPath('data.can_disburse', false);
    $this->postJson($urls['paid'].'/disburse', $payment)->assertConflict();
    $this->postJson($urls['paid'].'/cancel-disbursement')->assertConflict();
    foreach (['contributions' => 'shareholder_funds', 'income' => 'net_income'] as $key => $source) {
        $this->postJson($urls[$key].'/disburse', ['payment_reference' => $key, 'funding_source' => $source])->assertOk();
    }
    $outflows = $this->actingAs($this->manager)->getJson($cashReport)->assertOk()
        ->assertJsonCount(3, 'data.budget_disbursements')
        ->assertJsonPath('data.cash_flow_account.remaining_balance_cents', 349975)->json('data.budget_disbursements');
    expect(array_column($outflows, 'amount_cents', 'source'))
        ->toMatchArray(['linked_bank' => 150025, 'shareholder_funds' => 150025, 'net_income' => 150025]);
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

it('posts a budget card to the selected channel and records a linked Discord approver only once', function (string $decision): void {
    $channel = '111111111111111111';
    $message = '222222222222222222';
    $discordUser = '333333333333333333';
    $assistant = app(AssistantService::class);
    $assistant->update(['enabled' => true, 'discord_budget_channel_id' => $channel]);
    $token = $assistant->issueToken();
    $botUrl = '/api/v1/assistant/budget-approvals';
    $list = $botUrl.'?channel_id='.$channel;
    $identity = ['channel_id' => $channel, 'message_id' => $message];

    $id = $this->actingAs($this->treasury)->postJson($this->url, $this->requestData)->assertCreated()->json('data.id');
    $this->postJson($this->url.'/discord-link')->assertForbidden();
    $this->actingAs($this->manager)->getJson($list)->assertForbidden();
    $code = $this->postJson($this->url.'/discord-link')->assertOk()->json('data.code');
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson($botUrl.'?channel_id='.$message)->assertForbidden();
    $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.message_id', null);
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
        ->assertJsonPath('data.status', $decision)->assertJsonPath('data.reviewer_name', $this->manager->name);
    $this->postJson($card.'/decision', $input)->assertConflict();
    $this->getJson($list)->assertOk()->assertJsonPath('data.0.message_id', $message);
    $this->postJson($card.'/resolved', $identity)->assertNoContent();
    $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->treasury)->getJson($this->url)->assertOk()
        ->assertJsonPath('data.0.status', $decision)->assertJsonPath('data.0.discord_posted', true)
        ->assertJsonPath('data.0.can_disburse', $decision === 'approved')
        ->assertJsonPath('data.0.can_reapply', $decision === 'declined');
    $this->assertDatabaseHas('budget_requisitions', ['id' => $id, 'status' => $decision, 'decided_by' => $this->manager->id]);
})->with(['approved', 'declined']);
