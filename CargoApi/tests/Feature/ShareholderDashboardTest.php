<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\JournalCategory;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-07 18:00:00', 'UTC'));
    $this->manager = User::factory()->create();
    $this->manager->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $role = Role::create(['key' => 'shareholder', 'name' => 'Shareholder', 'status' => 'active']);
    $role->permissions()->attach(Permission::query()->where('key', 'shareholders.view')->firstOrFail());
    $this->shareholder = User::factory()->create(['role' => $role->key]);
    $this->dashboardPath = '/api/v1/shareholders/dashboard';
    $this->registerPath = '/api/v1/shareholders/register';
});

it('reads posted accounts for the selected and prior periods and uses Manila dates', function (): void {
    $this->seed(ChartOfAccountsSeeder::class);
    $account = fn (string $code): string => Account::query()->where('code', $code)->firstOrFail()->id;
    $post = fn (string $date, string $debit, string $credit, int $cents) => $this->actingAs($this->manager)
        ->postJson('/api/v1/accounting/journal', [
            'entry_date' => $date,
            'category' => JournalCategory::Operations->value,
            'memo' => 'Shareholder report fixture',
            'status' => 'posted',
            'lines' => [
                ['account_id' => $account($debit), 'side' => 'debit', 'amount_cents' => $cents],
                ['account_id' => $account($credit), 'side' => 'credit', 'amount_cents' => $cents],
            ],
        ])->assertCreated();

    $post('2026-05-31', '1100', '4010', 20_000);
    $post('2026-06-08', '1100', '4010', 100_000);
    $post('2026-06-08', '5010', '2010', 40_000);
    $post('2026-06-08', '5200', '2010', 10_000);
    $post('2026-06-09', '1100', '4010', 50_000);

    $this->actingAs($this->shareholder)->getJson($this->dashboardPath)
        ->assertOk()
        ->assertJsonPath('data.today', '2026-06-08')
        ->assertJsonPath('data.income.range', ['from' => '2026-06-01', 'to' => '2026-06-08'])
        ->assertJsonPath('data.income.revenue.total_cents', 100_000)
        ->assertJsonPath('data.income.expenses.total_cents', 50_000)
        ->assertJsonPath('data.income.gross_profit_cents', 60_000)
        ->assertJsonPath('data.income.net_income_cents', 50_000)
        ->assertJsonPath('data.previous.revenue_cents', 20_000)
        ->assertJsonPath('data.balance_sheet.assets.total_cents', 120_000)
        ->assertJsonPath('data.balance_sheet.equity.total_cents', 70_000);

    $this->getJson($this->dashboardPath.'?from=2026-05-31&to=2026-05-31')
        ->assertOk()->assertJsonPath('data.income.revenue.total_cents', 20_000);
    $this->getJson($this->dashboardPath.'?from=2026-06-01')->assertUnprocessable();
    $this->getJson($this->dashboardPath.'?from=2026-06-01&to=2026-06-09')->assertUnprocessable();
    $this->getJson($this->dashboardPath.'?from=2026-06-08&to=2026-06-01')->assertUnprocessable();

    $other = $this->makeCompany('Other operator');
    $otherManager = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherManager)->getJson($this->dashboardPath)
        ->assertOk()->assertJsonPath('data.income.revenue.total_cents', 0);
});

it('restricts register edits to company managers and rejects stale updates', function (): void {
    $data = ['version' => 0, 'holdings' => [
        ['name' => 'First holder', 'shares' => 75],
        ['name' => 'Second holder', 'shares' => 25],
    ]];

    $this->actingAs($this->shareholder)->putJson($this->registerPath, $data)->assertForbidden();
    $this->actingAs($this->manager)->putJson($this->registerPath, [
        'version' => 0, 'holdings' => [['name' => 'Invalid', 'shares' => 1.5]],
    ])->assertUnprocessable();
    $this->putJson($this->registerPath, $data)
        ->assertOk()->assertJsonPath('data.total_shares', 100)->assertJsonPath('data.version', 1);
    $this->putJson($this->registerPath, ['version' => 0, 'holdings' => []])->assertConflict();

    $this->actingAs($this->shareholder)->getJson($this->dashboardPath)
        ->assertOk()->assertJsonPath('data.share_register.holdings', $data['holdings']);

    $driver = $this->asCompany($this->company, fn () => User::factory()->create(['role' => 'driver']));
    $this->actingAs($driver)->getJson($this->dashboardPath)->assertForbidden();

    $other = $this->makeCompany('Other operator');
    $otherManager = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherManager)->getJson($this->dashboardPath)
        ->assertOk()->assertJsonPath('data.share_register.holdings', []);
});
