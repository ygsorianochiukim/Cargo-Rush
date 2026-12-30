<?php

declare(strict_types=1);

use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Services\PayablesService;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Models\NotificationItem;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->admin = User::factory()->create();
    $this->category = ExpenseCategory::create(['key' => 'test-electricity', 'name' => 'Electricity']);
    $this->payload = [
        'category_id' => $this->category->id,
        'name' => 'Office electricity',
        'payee' => 'Power company',
        'amount_cents' => 450_000,
        'interval_months' => 1,
        'next_due_on' => '2027-01-31',
    ];
    $this->travelTo(Carbon::parse('2027-01-27 23:50:00', 'Asia/Manila'));
});

it('records one payable and one reminder per recipient three Manila calendar days before the due date', function (): void {
    $accountant = User::factory()->create(['role' => 'accountant']);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    $id = $this->actingAs($this->admin)->postJson('/api/v1/expenses/scheduled', $this->payload)
        ->assertCreated()->assertJsonPath('data.next_due_on', '2027-01-31')->json('data.id');

    $this->artisan('cargo:scheduled-expenses')->assertSuccessful();
    expect(Expense::count())->toBe(0)->and(NotificationItem::count())->toBe(0);

    $this->travelTo(Carbon::parse('2027-01-28 00:10:00', 'Asia/Manila'));
    $this->artisan('cargo:scheduled-expenses')->expectsOutput('Recorded 1 scheduled expenses.')->assertSuccessful();
    $this->artisan('cargo:scheduled-expenses')->expectsOutput('Recorded 0 scheduled expenses.')->assertSuccessful();

    $expense = Expense::sole();
    expect($expense->scheduled_expense_id)->toBe($id)
        ->and(NotificationItem::query()->pluck('user_id')->all())->toEqualCanonicalizing([$this->admin->id, $accountant->id])
        ->and(NotificationItem::query()->where('user_id', $dispatcher->id)->exists())->toBeFalse()
        ->and(app(PayablesService::class)->outstandingAsOf(now('Asia/Manila')))->toBe(450_000);

    $this->getJson('/api/v1/expenses')->assertOk()
        ->assertJsonPath('data.0.status', 'pending')
        ->assertJsonPath('data.0.scheduled_due_on', '2027-01-31');
    $this->getJson('/api/v1/finance/payables')->assertOk()
        ->assertJsonPath('data.total_cents', 450_000)
        ->assertJsonFragment(['id' => $expense->id, 'due_on' => '2027-01-31', 'scheduled' => true]);
    $this->getJson('/api/v1/expenses/scheduled')->assertOk()
        ->assertJsonPath('data.0.next_due_on', '2027-02-28');

    $this->fundCashFlow(checking: 500_000);
    $url = "/api/v1/expenses/{$expense->id}";
    $payment = ['status' => 'active', 'date' => '2027-01-28'];
    $this->patchJson($url, $payment)->assertJsonValidationErrors('cash_flow_payment_source');
    $this->patchJson($url, [
        ...$payment,
        'cash_flow_payment_source' => 'checking',
        'budget_subcategory' => 'Operational',
    ])->assertOk();
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        'company_id' => $this->company->id,
        'checking_balance_cents' => 50_000,
    ]);
    $this->getJson('/api/v1/finance/payables')->assertOk()->assertJsonPath('data.total_cents', 0);
    $this->getJson('/api/v1/expenses/report?from=2027-01-01&to=2027-01-31')
        ->assertOk()->assertJsonPath('data.total_cents', 450_000);

    $this->travelTo(Carbon::parse('2027-02-25 08:00:00', 'Asia/Manila'));
    $this->artisan('cargo:scheduled-expenses')->assertSuccessful();
    $this->getJson('/api/v1/expenses/scheduled')->assertOk()
        ->assertJsonPath('data.0.next_due_on', '2027-03-31');
    expect(Expense::count())->toBe(2);
});

it('skips missed due dates during a pause and isolates schedules by company and permission', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/api/v1/expenses/scheduled', $this->payload)
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/expenses/scheduled/{$id}", ['active' => false])
        ->assertOk()->assertJsonPath('data.active', false);
    $this->travelTo(Carbon::parse('2027-03-01 08:00:00', 'Asia/Manila'));
    $this->artisan('cargo:scheduled-expenses')->assertSuccessful();
    expect(Expense::count())->toBe(0);

    $this->patchJson("/api/v1/expenses/scheduled/{$id}", ['active' => true])
        ->assertOk()->assertJsonPath('data.next_due_on', '2027-03-31');
    expect(Expense::count())->toBe(0);

    $company = $this->makeCompany('Other company');
    $outsider = $this->asCompany($company, fn () => User::factory()->create());
    $this->actingAs($outsider)->getJson('/api/v1/expenses/scheduled')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/v1/expenses/scheduled/{$id}", ['active' => false])->assertNotFound();
    $this->postJson('/api/v1/expenses/scheduled', [...$this->payload, 'next_due_on' => '2027-04-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');

    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $this->actingAs($dispatcher)->getJson('/api/v1/expenses/scheduled')->assertForbidden();
});
