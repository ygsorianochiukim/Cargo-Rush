<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Models\AssetCategory;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Customer\Models\Customer;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\JournalCategory;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-07 18:00:00', 'UTC'));
    $this->manager = User::factory()->create();
    $this->manager->forceFill(['portal_access' => ['shareholders' => true]])->save();
    $role = Role::create(['key' => 'shareholder', 'name' => 'Shareholder', 'status' => 'active']);
    $role->permissions()->attach(Permission::query()->where('key', 'shareholders.view')->firstOrFail());
    $this->shareholder = User::factory()->create(['role' => $role->key]);
    $this->dashboardPath = '/api/v1/shareholders/dashboard';
    $this->activityPath = '/api/v1/shareholders/financial-activity';
    $this->statisticsPath = '/api/v1/shareholders/financial-statistics';
    $this->registerPath = '/api/v1/shareholders/register';
});

it('shows the current company asset register separately from the selected financial period', function (): void {
    $url = '/api/v1/shareholders/assets';
    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($this->shareholder)->getJson($url)->assertOk()
        ->assertJsonCount(0, 'data.records')->assertJsonPath('data.totals.cost_cents', 0);
    $category = AssetCategory::create(['name' => 'Equipment']);
    Asset::create([
        'name' => 'Pallet jack', 'tag' => 'PJ-01', 'purchased_on' => '2025-03-06',
        'category_id' => $category->id, 'cost_cents' => 153_025, 'note' => 'Private notes', 'serial_no' => 'Private serial',
    ]);
    Asset::create(['name' => 'Desk', 'purchased_on' => '2026-06-03', 'cost_cents' => 0]);
    Asset::create(['name' => 'Monitor', 'status' => 'inactive']);
    Asset::create(['name' => 'Deleted asset', 'cost_cents' => 5_000])->delete();
    $this->asCompany($this->makeCompany('Other company'), fn () => Asset::create(['name' => 'Pallet jack', 'cost_cents' => 999_999]));
    $totals = ['count' => 3, 'cost_cents' => 153_025, 'missing_cost_count' => 1];
    $this->getJson($this->dashboardPath)->assertOk()->assertJsonPath('data.asset_register', $totals);
    $this->getJson($url)->assertOk()->assertJsonPath('data.totals', $totals)
        ->assertJsonCount(3, 'data.records')->assertJsonPath('data.records.0.cost_cents', 0)
        ->assertJsonPath('data.records.1.category', 'Equipment')->assertJsonPath('data.records.1.tag', 'PJ-01')
        ->assertJsonPath('data.records.2.cost_cents', null)->assertJsonPath('data.records.2.status', 'inactive')
        ->assertJsonMissingPath('data.records.1.serial_no')->assertJsonMissingPath('data.records.1.note')
        ->assertJsonMissingPath('data.records.1.custodian_id');
    foreach (['pallet', 'PJ-01', 'equipment'] as $search) {
        $this->getJson($url.'?search='.$search)->assertOk()->assertJsonCount(1, 'data.records')
            ->assertJsonPath('data.totals.cost_cents', 153_025)->assertJsonPath('data.totals.missing_cost_count', 0);
    }
    $this->getJson('/api/v1/assets')->assertForbidden();
});

it('keeps purchase costs across pages and orders the most expensive assets first', function (): void {
    foreach (range(1, 21) as $cost) {
        Asset::create(['name' => 'Tool '.$cost, 'cost_cents' => $cost]);
    }
    $url = '/api/v1/shareholders/assets?sort=cost';
    $this->actingAs($this->shareholder)->getJson($url)->assertOk()->assertJsonCount(20, 'data.records')
        ->assertJsonPath('data.records.0.cost_cents', 21)->assertJsonPath('data.totals.cost_cents', 231);
    $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data.records')
        ->assertJsonPath('data.records.0.cost_cents', 1)->assertJsonPath('data.totals.cost_cents', 231);
    $this->getJson($url.'&page=2&per_page=5')->assertOk()->assertJsonCount(5, 'data.records')
        ->assertJsonPath('data.records.0.cost_cents', 16)->assertJsonPath('data.last_page', 5)
        ->assertJsonPath('data.totals.cost_cents', 231);
    $this->getJson($url.'&per_page=0')->assertUnprocessable();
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
    $post('2026-05-31', '5200', '2010', 10_000);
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
        ->assertJsonPath('data.previous.revenue.groups.0.accounts.0.code', '4010')
        ->assertJsonPath('data.previous.expenses.groups.0.accounts.0.balance_cents', 10_000)
        ->assertJsonPath('data.previous.expenses.total_cents', 10_000)
        ->assertJsonPath('data.balance_sheet.assets.total_cents', 120_000)
        ->assertJsonPath('data.balance_sheet.equity.total_cents', 60_000)
        ->assertJsonMissingPath('data.outstanding');

    $this->getJson($this->activityPath.'?type=expenses')
        ->assertOk()
        ->assertJsonCount(2, 'data.records')
        ->assertJsonFragment(['category' => '5200 · Office salaries', 'amount_cents' => 10_000, 'date' => '2026-06-08', 'status' => 'Posted'])
        ->assertDontSee('Shareholder report fixture');
    $this->getJson($this->activityPath.'?type=expenses&from=2026-05-31&to=2026-05-31')
        ->assertOk()
        ->assertJsonCount(1, 'data.records')
        ->assertJsonPath('data.records.0.date', '2026-05-31');
    $this->getJson($this->activityPath.'?from=2026-06-01&to=2026-06-09')->assertUnprocessable();

    $this->getJson($this->statisticsPath)
        ->assertOk()
        ->assertJsonPath('data.expenses.currency', 'PHP')
        ->assertJsonPath('data.expenses.total_cents', 50_000)
        ->assertJsonFragment(['label' => 'Cost of services', 'amount_cents' => 40_000])
        ->assertDontSee('Shareholder report fixture');
    $this->getJson($this->statisticsPath.'?from=2026-05-31&to=2026-05-31')
        ->assertOk()->assertJsonPath('data.expenses.total_cents', 10_000);
    $this->getJson($this->statisticsPath.'?from=2026-06-01&to=2026-06-09')->assertUnprocessable();

    $this->getJson($this->dashboardPath.'?from=2026-05-31&to=2026-05-31')
        ->assertOk()->assertJsonPath('data.income.revenue.total_cents', 20_000);
    $this->getJson($this->dashboardPath.'?from=2026-06-01')->assertUnprocessable();
    $this->getJson($this->dashboardPath.'?from=2026-06-01&to=2026-06-09')->assertUnprocessable();
    $this->getJson($this->dashboardPath.'?from=2026-06-08&to=2026-06-01')->assertUnprocessable();

    $this->getJson($this->dashboardPath.'?cutoff=2026-06-08')->assertOk()
        ->assertJsonPath('data.cutoff', ['from' => '2026-06-06', 'to' => '2026-06-08'])
        ->assertJsonPath('data.recent_cutoffs.0.from', '2026-06-06')
        ->assertJsonPath('data.previous.range', ['from' => '2026-05-26', 'to' => '2026-06-05'])
        ->assertJsonPath('data.income.revenue.total_cents', 100_000)
        ->assertJsonPath('data.income.expenses.total_cents', 50_000)
        ->assertJsonPath('data.income.net_income_cents', 50_000);
    $this->getJson($this->dashboardPath.'?cutoff=2026-06-09')->assertUnprocessable();
    $this->getJson($this->dashboardPath.'?cutoff=2026-06-08&from=2026-06-01&to=2026-06-08')->assertUnprocessable();

    $quarterly = '/api/v1/shareholders/quarterly-summary';
    $this->getJson($quarterly)->assertOk()->assertJsonPath('data.year', 2026)
        ->assertJsonCount(2, 'data.quarters')
        ->assertJsonPath('data.quarters.0.in_progress', false)
        ->assertJsonPath('data.quarters.1', [
            'quarter' => 2, 'range' => ['from' => '2026-04-01', 'to' => '2026-06-08'], 'in_progress' => true,
            'revenue_cents' => 120_000, 'expenses_cents' => 60_000, 'receivables_cents' => 0, 'net_income_cents' => 60_000,
        ]);
    $this->getJson($quarterly.'?year=2025')->assertOk()->assertJsonCount(4, 'data.quarters')
        ->assertJsonPath('data.quarters.3.range.to', '2025-12-31');
    $this->getJson($quarterly.'?year=2027')->assertUnprocessable();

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
    $this->getJson('/api/v1/shareholders/assets')->assertForbidden();
    $this->getJson($this->activityPath)->assertForbidden();
    $this->getJson($this->statisticsPath)->assertForbidden();
    $this->getJson('/api/v1/shareholders/quarterly-summary')->assertForbidden();

    $other = $this->makeCompany('Other operator');
    $otherManager = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherManager)->getJson($this->dashboardPath)
        ->assertOk()->assertJsonPath('data.share_register.holdings', []);
});

it('records share purchases and issues a private certificate only after confirmed payment', function (): void {
    $base = '/api/v1/shareholders/shares';
    $this->actingAs($this->manager)->putJson($this->registerPath, [
        'version' => 0,
        'holdings' => [['name' => 'Opening holder', 'shares' => 20]],
    ])->assertOk();
    $this->putJson($base.'/offer', ['authorized_shares' => 100, 'unit_price_cents' => 1500])
        ->assertOk()->assertJsonPath('data.available_shares', 80);

    $input = ['shares' => 60, 'unit_price_cents' => 1500, 'request_key' => (string) Str::uuid()];
    $this->actingAs($this->shareholder)->putJson($base.'/offer', [])->assertForbidden();
    $this->postJson($base.'/purchases', [...$input, 'unit_price_cents' => 1400])->assertConflict();
    $purchase = $this->postJson($base.'/purchases', $input)->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.certificate_number', null)->json('data');
    $this->postJson($base.'/purchases', $input)->assertOk()->assertJsonPath('data.id', $purchase['id']);
    $record = $base.'/purchases/'.$purchase['id'];
    $certificate = $record.'/certificate';
    $this->getJson($certificate)->assertNotFound();
    $this->patchJson($record, ['status' => 'completed'])->assertForbidden();

    $otherBuyer = User::factory()->create(['role' => $this->shareholder->role]);
    $this->actingAs($otherBuyer)->getJson($base)->assertOk()->assertJsonCount(0, 'data.purchases');
    $otherId = $this->postJson($base.'/purchases', [...$input, 'shares' => 30])
        ->assertCreated()->json('data.id');
    $this->actingAs($this->manager)->getJson($base.'?per_page=1')
        ->assertOk()->assertJsonCount(1, 'data.purchases')->assertJsonPath('data.total', 2);

    $payment = ['status' => 'completed', 'payment_reference' => 'test-001', 'received_cents' => 90_000];
    $this->patchJson($record, [...$payment, 'received_cents' => 1])->assertUnprocessable();
    $this->patchJson($record, $payment)->assertOk()->assertJsonPath('data.status', 'completed');
    $this->patchJson($record, $payment)->assertOk();
    $this->patchJson($base.'/purchases/'.$otherId, [...$payment, 'received_cents' => 45_000])
        ->assertConflict();
    $this->patchJson($base.'/purchases/'.$otherId, ['status' => 'rejected'])
        ->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->putJson($this->registerPath, ['version' => 1, 'holdings' => [['name' => 'Opening holder', 'shares' => 41]]])
        ->assertUnprocessable();
    $this->getJson($this->dashboardPath)->assertOk()
        ->assertJsonPath('data.share_register.total_shares', 80)
        ->assertJsonPath('data.share_register.purchased_holdings.0.shares', 60);

    $this->actingAs($this->shareholder)->getJson($base)->assertOk()
        ->assertJsonPath('data.availability.available_shares', 20)
        ->assertJsonCount(1, 'data.purchases');
    $number = $this->getJson($certificate)->assertOk()
        ->assertJsonPath('data.buyer_name', $this->shareholder->name)
        ->assertJsonPath('data.shares', 60)->json('data.certificate_number');
    expect($number)->toStartWith('SC-');
    $this->actingAs($otherBuyer)->getJson($certificate)->assertNotFound();
    $this->getJson($base.'/purchases/'.$otherId.'/certificate')->assertNotFound();

    $otherCompany = $this->makeCompany('Separate issuer');
    $otherManager = $this->asCompany($otherCompany, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherManager)->getJson($certificate)->assertNotFound();
});

it('requires sign-in for financial activity', function (): void {
    $this->getJson($this->activityPath)->assertUnauthorized();
});

it('updates shareholder balances from company finance records without exposing counterparties', function (): void {
    $this->seed(ChartOfAccountsSeeder::class);
    $customer = Customer::create(['name' => 'Private customer account', 'contact' => 'customer@example.test']);
    $category = ExpenseCategory::create(['name' => 'Test transport fees', 'key' => 'test-transport-fees']);
    Expense::create([
        'category_id' => $category->id, 'date' => '2026-06-08', 'amount_cents' => 12_000,
        'currency' => 'PHP', 'status' => 'pending', 'payee' => 'Private expense payee',
    ]);
    $invoice = fn (array $fields): string => $this->actingAs($this->manager)
        ->postJson('/api/v1/billing', [
            'customer_id' => $customer->id, 'direction' => 'receivable', 'issued_at' => '2026-05-30',
            'due_at' => '2026-06-07', 'amount_cents' => 100_000, ...$fields,
        ])->assertCreated()->json('data.id');
    $customerInvoice = $invoice([]);
    $futureInvoice = $invoice(['issued_at' => '2026-06-09', 'due_at' => '2026-06-10']);
    $bill = $invoice(['direction' => 'payable', 'payee' => 'Private supplier', 'amount_cents' => 80_000]);
    $customerDue = Invoice::findOrFail($customerInvoice)->dueCents();

    $this->actingAs($this->shareholder)->getJson($this->activityPath)
        ->assertOk()
        ->assertJsonPath('data.updated_at', '2026-06-08T02:00:00+08:00')
        ->assertJsonPath('data.total', 1)
        ->assertJsonCount(1, 'data.records')
        ->assertJsonPath('data.records.0.reference', Invoice::findOrFail($customerInvoice)->number)
        ->assertJsonPath('data.records.0.amount_cents', $customerDue)
        ->assertJsonPath('data.records.0.status', 'Overdue')
        ->assertDontSee('Private customer account')
        ->assertDontSee($futureInvoice);

    $this->getJson($this->activityPath.'?type=payables')
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonCount(2, 'data.records')
        ->assertJsonFragment(['category' => 'Supplier bills', 'amount_cents' => 80_000, 'status' => 'Overdue'])
        ->assertJsonFragment(['category' => 'Other spend', 'amount_cents' => 12_000, 'status' => 'Open'])
        ->assertDontSee('Private expense payee')
        ->assertDontSee('Private supplier');

    $pay = fn (string $invoiceId, string $direction, int $cents) => $this->actingAs($this->manager)
        ->postJson('/api/v1/payments', [
            'customer_id' => $customer->id, 'direction' => $direction, 'paid_on' => '2026-06-08',
            'amount_cents' => $cents, 'method' => 'bank_transfer',
            ...($direction === 'payable' ? ['funding_source' => 'savings', 'budget_subcategory' => 'Operational'] : []),
            'reference' => 'Private bank reference', 'notes' => 'Private payment note',
            'allocations' => [['invoice_id' => $invoiceId, 'amount_cents' => $cents]],
        ])->assertCreated();
    $pay($customerInvoice, 'receivable', 30_000);
    $pay($bill, 'payable', 20_000);

    $this->actingAs($this->shareholder)->getJson($this->activityPath)
        ->assertOk()
        ->assertJsonPath('data.records.0.amount_cents', $customerDue - 30_000);

    $this->getJson($this->activityPath.'?type=payables')
        ->assertOk()
        ->assertJsonFragment(['category' => 'Supplier bills', 'amount_cents' => 60_000, 'status' => 'Overdue']);

    $this->getJson($this->activityPath.'?type=payments')
        ->assertOk()
        ->assertJsonCount(2, 'data.records')
        ->assertJsonFragment(['category' => 'Customer collection', 'amount_cents' => 30_000, 'status' => 'Received'])
        ->assertJsonFragment(['category' => 'Supplier payment', 'amount_cents' => 20_000, 'status' => 'Paid'])
        ->assertJsonFragment(['invoice_references' => [Invoice::findOrFail($customerInvoice)->number]])
        ->assertDontSee('Private bank reference')
        ->assertDontSee('Private payment note');
    $this->getJson($this->activityPath.'?type=payments&from=2026-05-24&to=2026-05-31')
        ->assertOk()->assertJsonCount(0, 'data.records');

    $this->getJson($this->statisticsPath)
        ->assertOk()
        ->assertJsonFragment(['currency' => 'PHP', 'overdue_cents' => $customerDue - 30_000, 'not_overdue_cents' => 0])
        ->assertJsonFragment(['currency' => 'PHP', 'overdue_cents' => 60_000, 'not_overdue_cents' => 12_000])
        ->assertJsonPath('data.payments', [['currency' => 'PHP', 'received_cents' => 30_000, 'paid_cents' => 20_000]])
        ->assertDontSee('Private bank reference');
    $this->getJson($this->statisticsPath.'?from=2026-05-24&to=2026-05-31')
        ->assertOk()->assertJsonPath('data.payments', [])
        ->assertJsonPath('data.receivables.0.overdue_cents', $customerDue - 30_000);

    $invoice(['currency' => 'USD', 'amount_cents' => 25_000]);
    $this->actingAs($this->shareholder)->getJson($this->dashboardPath)->assertOk()
        ->assertJsonPath('data.receivables_cents', 0)
        ->assertJsonPath('data.previous.receivables_cents', $customerDue)
        ->assertJsonPath('data.previous.invoices.issued_cents', $customerDue)
        ->assertJsonPath('data.previous.invoices.applied_cents', 0)
        ->assertJsonPath('data.invoices.issued_cents', 0)
        ->assertJsonPath('data.invoices.open_count', 0)
        ->assertDontSee('Private customer account');
    $this->getJson($this->dashboardPath.'?from=2026-06-01&to=2026-06-07')->assertOk()
        ->assertJsonPath('data.receivables_cents', 0);

    $cutoffInvoice = $invoice(['issued_at' => '2026-06-03', 'due_at' => '2026-06-06']);
    $invoice(['issued_at' => '2026-06-03', 'currency' => 'USD']);
    $pay($cutoffInvoice, 'receivable', 20_000);
    $this->actingAs($this->shareholder)->getJson($this->activityPath.'?type=receivables&from=2026-06-01&to=2026-06-07')
        ->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.records.0.key', 'invoice:'.$cutoffInvoice)
        ->assertJsonPath('data.records.0.amount_cents', Invoice::findOrFail($cutoffInvoice)->dueCents())
        ->assertJsonPath('data.records.0.status', 'Overdue');
    $cutoffDue = Invoice::findOrFail($cutoffInvoice)->dueCents();
    $this->getJson($this->dashboardPath.'?from=2026-06-01&to=2026-06-07')->assertOk()
        ->assertJsonPath('data.receivables_cents', $cutoffDue)
        ->assertJsonPath('data.invoices.open_count', 1)
        ->assertJsonPath('data.invoices.overdue_cents', $cutoffDue)
        ->assertJsonPath('data.invoices.applied_cents', 0);
    $this->getJson($this->dashboardPath.'?from=2026-06-01&to=2026-06-08')->assertOk()
        ->assertJsonPath('data.invoices.issued_cents', $cutoffDue)
        ->assertJsonPath('data.invoices.applied_cents', 20_000)
        ->assertJsonPath('data.receivables_cents', $cutoffDue - 20_000)
        ->assertDontSee('Private customer account');
    $this->getJson('/api/v1/shareholders/quarterly-summary')->assertOk()
        ->assertJsonPath('data.quarters.1.receivables_cents', $customerDue + $cutoffDue - 50_000);

    $other = $this->makeCompany('Another company');
    $otherOwner = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherOwner)->getJson($this->activityPath)
        ->assertOk()->assertJsonCount(0, 'data.records');
    $this->getJson($this->activityPath.'?type=payables')->assertOk()->assertJsonCount(0, 'data.records');
    $this->getJson($this->activityPath.'?type=payments')->assertOk()->assertJsonCount(0, 'data.records');
    $this->getJson($this->statisticsPath)->assertOk()
        ->assertJsonPath('data.receivables', [])->assertJsonPath('data.payables', [])
        ->assertJsonPath('data.expenses.total_cents', 0)->assertJsonPath('data.payments', []);
    $this->getJson($this->dashboardPath)->assertOk()->assertJsonPath('data.receivables_cents', 0);
});

it('returns bounded pages of payment records', function (): void {
    for ($i = 1; $i <= 26; $i++) {
        Payment::create([
            'direction' => 'receivable', 'amount_cents' => $i * 100,
            'currency' => 'PHP', 'paid_on' => '2026-06-08', 'method' => 'cash',
        ]);
    }
    $this->actingAs($this->shareholder)->getJson($this->activityPath.'?type=payments&page=1')
        ->assertOk()->assertJsonCount(25, 'data.records')
        ->assertJsonPath('data.per_page', 25)->assertJsonPath('data.has_more', true);
    $this->getJson($this->activityPath.'?type=payments&page=2')
        ->assertOk()->assertJsonCount(1, 'data.records')->assertJsonPath('data.has_more', false);
    $this->getJson($this->activityPath.'?type=payments&page=2&per_page=10')
        ->assertOk()->assertJsonCount(10, 'data.records')
        ->assertJsonPath('data.page', 2)->assertJsonPath('data.per_page', 10)
        ->assertJsonPath('data.total', 26)->assertJsonPath('data.last_page', 3);
    $this->getJson($this->activityPath.'?type=payments&page=4&per_page=10')
        ->assertOk()->assertJsonCount(6, 'data.records')->assertJsonPath('data.page', 3);
    $this->getJson($this->activityPath.'?type=expenses&page=4&per_page=10')
        ->assertOk()->assertJsonCount(0, 'data.records')
        ->assertJsonPath('data.total', 0)->assertJsonPath('data.page', 1);
    $this->getJson($this->activityPath.'?type=payments&per_page=100')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->getJson($this->activityPath.'?type=invalid')->assertUnprocessable();

    Payment::create([
        'direction' => 'payable', 'amount_cents' => 2_500,
        'currency' => 'USD', 'paid_on' => '2026-06-08', 'method' => 'cash',
    ]);
    $this->getJson($this->statisticsPath)->assertOk()
        ->assertJsonFragment(['currency' => 'PHP', 'received_cents' => 35_100, 'paid_cents' => 0])
        ->assertJsonFragment(['currency' => 'USD', 'received_cents' => 0, 'paid_cents' => 2_500]);
});

it('publishes cash inputs only to shareholders in the company and rejects invalid or stale reports', function (): void {
    $path = '/api/v1/shareholders/cash-report';
    $month = array_fill_keys(explode(' ', 'opening customer_receipts other_receipts fuel_tolls crew_pay subcontractors repairs overhead equipment_purchases asset_sales contributions new_loans principal_paid dividends book_cash invoices_issued customer_unpaid customer_overdue supplier_unpaid supplier_overdue'), 0);
    $week = [
        'customer_receipts' => 290_000_00,
        'other_receipts' => 0,
        'fuel_tolls_crew' => 185_000_00,
        'subcontractors' => 180_000_00,
        'other_payments' => 55_000_00,
        'principal_equipment' => 0,
    ];
    $data = [
        'version' => 0,
        'reserve' => 500_000_00,
        'delayed_receipt' => 180_000_00,
        'first_week_ending' => '2026-06-07',
        'months' => [
            [...$month, 'month' => '2026-04'],
            [...$month, 'month' => '2026-05', 'opening' => -1],
        ],
        'weeks' => array_fill(0, 4, $week),
    ];

    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($this->shareholder)->getJson($path)
        ->assertOk()->assertJsonPath('data.report', null);
    $this->putJson($path, $data)->assertForbidden();

    $this->actingAs($this->manager)->putJson($path, [...$data, 'delayed_receipt' => 290_000_01])
        ->assertUnprocessable()->assertJsonValidationErrors('delayed_receipt');
    $this->putJson($path, [...$data, 'first_week_ending' => '2026-05-31'])
        ->assertUnprocessable()->assertJsonValidationErrors('first_week_ending');
    $this->putJson($path, $data)->assertOk()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.reserve', 500_000_00);
    $this->putJson($path, $data)->assertConflict();

    $this->actingAs($this->shareholder)->getJson($path)
        ->assertOk()
        ->assertJsonPath('data.report.delayed_receipt', 180_000_00)
        ->assertJsonPath('data.report.months.1.opening', -1)
        ->assertJsonCount(4, 'data.report.weeks');

    $driver = $this->asCompany($this->company, fn () => User::factory()->create(['role' => 'driver']));
    $this->actingAs($driver)->getJson($path)->assertForbidden();

    $other = $this->makeCompany('Another haulier');
    $otherOwner = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    $this->actingAs($otherOwner)->getJson($path)
        ->assertOk()->assertJsonPath('data.report', null);
});

it('locks the recorded cash flow balances after each save until a developer grants another edit', function (): void {
    $path = '/api/v1/shareholders/cash-flow-account';
    $cashReport = '/api/v1/shareholders/cash-report';
    $grant = '/api/v1/access/portals/'.$this->shareholder->id;
    $developer = User::factory()->create();
    $developer->forceFill(['developer_access' => true])->save();
    $ceo = User::factory()->create(['role' => 'ceo']);
    $ceoGrant = '/api/v1/access/portals/'.$ceo->id;
    $oneEdit = ['shareholders' => true, 'marketing' => null, 'cash_flow_account_link' => true];

    $bank = PaymentSource::create([
        'name' => 'Operating bank', 'kind' => 'bank', 'provider' => 'Company Bank',
        'last_four' => '0412', 'note' => 'Internal accounting note', 'status' => 'active',
    ]);
    $replacement = PaymentSource::create(['name' => 'Reserve bank', 'kind' => 'bank', 'status' => 'active']);
    $inactive = PaymentSource::create(['name' => 'Old bank', 'kind' => 'bank', 'status' => 'inactive']);
    $cash = PaymentSource::create(['name' => 'Office cash', 'kind' => 'cash', 'status' => 'active']);
    $other = $this->makeCompany('Separate bank owner');
    [$otherOwner, $foreignBank] = $this->asCompany($other, fn () => [
        User::factory()->create(['role' => 'owner']),
        PaymentSource::create(['name' => 'Foreign bank', 'kind' => 'bank', 'status' => 'active']),
    ]);

    $selection = ['payment_source_id' => $bank->id, 'remaining_balance_cents' => 120_035];
    $balances = ['cash_on_hand_cents' => 5_025, 'checking_balance_cents' => -1_500, 'savings_balance_cents' => 0];
    $this->putJson($path, $selection)->assertUnauthorized();
    $this->actingAs($this->manager)->putJson($path, $selection)->assertForbidden();
    $this->actingAs($this->shareholder)->getJson($path.'/options')->assertForbidden();
    $this->putJson($grant, $oneEdit)->assertForbidden();
    $this->getJson($this->dashboardPath)->assertOk()->assertJsonPath('data.cash_flow_account', null);

    $this->actingAs($developer)->putJson($grant, ['shareholders' => false, 'marketing' => null, 'cash_flow_account_link' => true])
        ->assertOk()->assertJsonPath('data.access.cash_flow_account_link', false);
    $this->patchJson($grant, ['cash_flow_account_link' => true])->assertUnprocessable();
    $this->patchJson('/api/v1/access/portals/'.$otherOwner->id, ['cash_flow_account_link' => true])->assertNotFound();
    $this->actingAs($this->shareholder->fresh())->putJson($path, $selection)->assertForbidden();
    $this->actingAs($developer)->putJson($grant, ['shareholders' => null, 'marketing' => null])
        ->assertOk()->assertJsonPath('data.access.cash_flow_account_link', true);
    $this->putJson($ceoGrant, $oneEdit)->assertOk()->assertJsonPath('data.access.cash_flow_account_link', true);

    $this->actingAs($this->shareholder->fresh())->getJson($path.'/options')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $bank->id)->assertJsonPath('data.1.id', $replacement->id);
    $this->putJson($cashReport, [])->assertForbidden();
    $this->putJson($path, ['payment_source_id' => $bank->id])->assertUnprocessable()->assertJsonValidationErrors('remaining_balance_cents');
    $this->putJson($path, [...$selection, 'cash_on_hand_cents' => -1, 'savings_balance_cents' => 12.25])
        ->assertUnprocessable()->assertJsonValidationErrors(['cash_on_hand_cents', 'savings_balance_cents']);
    foreach ([$foreignBank, $cash, $inactive] as $ineligible) {
        $this->putJson($path, [...$selection, 'payment_source_id' => $ineligible->id])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_source_id');
    }

    $summary = [
        'id' => $bank->id, 'name' => 'Operating bank', 'provider' => 'Company Bank', 'last_four' => '0412',
        'remaining_balance_cents' => 120_035, ...$balances, 'coop_balance_cents' => 0, 'company_fund_cents' => 3_525,
        'balance_recorded_at' => now()->toIso8601String(), 'fund_version' => 1,
    ];
    $this->putJson($path, [...$selection, ...$balances])->assertOk()->assertJsonPath('data', $summary);
    $this->putJson($path, [...$selection, 'remaining_balance_cents' => 0])->assertForbidden();
    $this->actingAs($ceo->fresh())->getJson($cashReport)->assertOk()
        ->assertJsonPath('data.can_edit_cash_flow_account', false)
        ->assertJsonPath('data.cash_flow_account', $summary);
    $this->putJson($path, $selection)->assertForbidden();
    $this->patchJson($ceoGrant, ['cash_flow_account_link' => true])->assertForbidden();

    $this->actingAs($this->manager)->getJson($this->dashboardPath)->assertOk()->assertJsonPath('data.cash_flow_account', $summary);
    $this->getJson($cashReport)->assertOk()->assertJsonPath('data.cash_flow_account', $summary);
    $this->actingAs($otherOwner)->getJson($this->dashboardPath)->assertOk()->assertJsonPath('data.cash_flow_account', null);

    $this->actingAs($developer)->putJson($ceoGrant, ['shareholders' => true, 'marketing' => null])
        ->assertOk()->assertJsonPath('data.overrides.cash_flow_account_link', false);
    $this->patchJson($ceoGrant, ['cash_flow_account_link' => true])->assertOk()
        ->assertJsonPath('data.overrides', [
            'shareholders' => true,
            'marketing' => null,
            'coop' => null,
            'cash_flow_account_link' => true,
            'shareholder_document_upload' => null,
            'shareholder_document_companies' => null,
        ])
        ->assertJsonPath('data.access.cash_flow_account_link', true);
    $this->actingAs($ceo->fresh())->putJson($path, [...$selection, 'cash_on_hand_cents' => 0, 'savings_balance_cents' => null])
        ->assertOk()->assertJsonPath('data.remaining_balance_cents', 120_035)
        ->assertJsonPath('data.cash_on_hand_cents', 0)
        ->assertJsonPath('data.checking_balance_cents', -1_500)
        ->assertJsonPath('data.savings_balance_cents', null);
    $this->assertDatabaseHas('shareholder_resolutions', [
        'company_id' => $this->company->id, 'kind' => 'cash_account', 'submitted_by' => $ceo->id, 'status' => 'published',
    ]);
    $this->putJson($path, $selection)->assertForbidden();
    $this->actingAs($developer)->patchJson($ceoGrant, ['cash_flow_account_link' => true])->assertOk();
    $this->patchJson($ceoGrant, ['cash_flow_account_link' => false])->assertOk()
        ->assertJsonPath('data.access.cash_flow_account_link', false);
    $this->patchJson($ceoGrant, ['cash_flow_account_link' => true])->assertOk();
    $this->actingAs($ceo->fresh())->putJson($path, ['payment_source_id' => $replacement->id, 'remaining_balance_cents' => -2_000])
        ->assertOk()->assertJsonPath('data.remaining_balance_cents', -2_000)
        ->assertJsonPath('data.cash_on_hand_cents', 0)
        ->assertJsonPath('data.checking_balance_cents', -1_500);
    $this->actingAs($ceo->fresh())->getJson($cashReport)->assertOk()->assertJsonPath('data.cash_flow_account.id', $replacement->id);
    $replacement->update(['status' => 'inactive']);
    $this->getJson($cashReport)->assertOk()->assertJsonPath('data.cash_flow_account.id', null)
        ->assertJsonPath('data.cash_flow_account.company_fund_cents', -1_500);
    $replacement->forceDelete();
    $this->assertDatabaseHas('company_cash_flow_accounts', [
        'company_id' => $this->company->id, 'payment_source_id' => null, 'checking_balance_cents' => -1_500,
    ]);
});

it('requires the budget approval workflow even when a shareholder has a balance edit grant', function (): void {
    $path = '/api/v1/shareholders/cash-flow-account';
    $developer = User::factory()->create();
    $developer->forceFill(['developer_access' => true])->save();
    $grant = '/api/v1/access/portals/'.$this->shareholder->id;
    $bank = PaymentSource::create(['name' => 'Funding bank', 'kind' => 'bank', 'status' => 'active']);
    $opening = ['payment_source_id' => $bank->id, 'remaining_balance_cents' => 120_000,
        'savings_balance_cents' => 120_000, 'cash_on_hand_cents' => 1_200, 'checking_balance_cents' => 5_000];
    $this->actingAs($developer)->patchJson($grant, ['cash_flow_account_link' => true])->assertOk();
    $this->actingAs($this->shareholder->fresh())->putJson($path, $opening)->assertOk()->assertJsonPath('data.company_fund_cents', 126_200);
    $this->actingAs($developer)->patchJson($grant, ['cash_flow_account_link' => true])->assertOk();
    $this->actingAs($this->shareholder->fresh())->postJson($path.'/transfers', [
        'request_key' => (string) Str::uuid(), 'destination' => 'checking', 'amount_cents' => 20_000,
    ])->assertNotFound();
    $this->getJson($path.'/options')->assertOk();
    $this->assertDatabaseMissing('company_cash_flow_movements', ['company_id' => $this->company->id, 'kind' => 'transfer']);
});

it('returns unused money to Savings exactly once without changing total company funds', function (string $source): void {
    $path = '/api/v1/shareholders/cash-flow-account/refunds';
    $opening = ['company_id' => $this->company->id, 'cash_on_hand_cents' => 10_050, 'checking_balance_cents' => 30_000,
        'savings_balance_cents' => 75_000, 'fund_version' => 3];
    DB::table('company_cash_flow_accounts')->insert($opening);
    $input = ['request_key' => (string) Str::uuid(), 'source' => $source, 'amount_cents' => 10_050, 'fund_version' => 3];
    $this->postJson($path, $input)->assertUnauthorized();
    $this->actingAs($this->shareholder)->postJson($path, $input)->assertForbidden();
    $this->actingAs($this->manager);
    foreach (['source' => 'savings', 'amount_cents' => 0, 'request_key' => 'invalid', 'fund_version' => null] as $key => $value) {
        $this->postJson($path, [...$input, $key => $value])->assertUnprocessable()->assertJsonValidationErrors($key);
    }
    $this->postJson($path, [...$input, 'amount_cents' => 30_001])->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $this->assertDatabaseHas('company_cash_flow_accounts', $opening);

    foreach ([1, 2] as $attempt) {
        $this->postJson($path, $input)->assertOk()
            ->assertJsonPath('data.cash_on_hand_cents', $source === 'cash_on_hand' ? 0 : 10_050)
            ->assertJsonPath('data.checking_balance_cents', $source === 'checking' ? 19_950 : 30_000)
            ->assertJsonPath('data.savings_balance_cents', 85_050)
            ->assertJsonPath('data.company_fund_cents', 115_050)
            ->assertJsonPath('data.fund_version', 4);
    }
    $this->postJson($path, [...$input, 'amount_cents' => 1])->assertConflict();
    $this->postJson($path, [...$input, 'request_key' => (string) Str::uuid()])->assertConflict();
    $this->assertDatabaseCount('shareholder_resolutions', 1);
    $this->getJson('/api/v1/shareholders/cash-flow/history?type=refund')->assertOk()
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.kind', 'savings_refund')
        ->assertJsonPath('data.entries.0.recorder_name', $this->manager->name)
        ->assertJsonPath('data.entries.0.savings_change_cents', 10_050)
        ->assertJsonPath('data.entries.0.company_fund_after_cents', 115_050);
})->with(['cash_on_hand', 'checking']);

it('filters the fund history by Manila dates and keeps it within the shareholders tenant', function (): void {
    $history = '/api/v1/shareholders/cash-flow/history';
    $viewerWithoutAccess = User::factory()->create(['role' => 'driver']);
    $this->getJson($history)->assertUnauthorized();
    $this->actingAs($viewerWithoutAccess)->getJson($history)->assertForbidden();
    $other = $this->makeCompany('Another fund');
    $otherOwner = $this->asCompany($other, fn () => User::factory()->create(['role' => 'owner']));
    foreach ([
        [$this->company->id, 'billing_receipt', '2026-06-07 15:59:59'],
        [$this->company->id, 'billing_receipt', '2026-06-07 16:00:00'],
        [$this->company->id, 'budget_approval', '2026-06-08 00:00:00'],
        [$other->id, 'billing_receipt', '2026-06-08 07:00:00'],
        [$this->company->id, 'billing_receipt', '2026-06-08 16:00:00'],
    ] as [$company, $kind, $time]) {
        DB::table('company_cash_flow_movements')->insert([
            'company_id' => $company, 'kind' => $kind, 'reference' => (string) Str::ulid(),
            'savings_balance_cents' => 1_000, 'created_at' => $time,
        ]);
    }
    DB::table('company_cash_flow_movements')->insert([
        'company_id' => $this->company->id, 'kind' => 'transfer', 'reference' => (string) Str::uuid(),
        'recorded_by' => $this->manager->id, 'created_at' => '2026-06-09 00:00:00',
    ]);

    $this->actingAs($this->shareholder)->getJson($history.'?from=2026-06-08&to=2026-06-08&type=billing')->assertOk()
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.approver_name', null)
        ->assertJsonPath('data.entries.0.recorded_at', '2026-06-07T16:00:00+00:00')
        ->assertJsonPath('data.entries.0.company_fund_after_cents', null);
    $this->getJson($history.'?from=2026-06-08&to=2026-06-07')->assertUnprocessable();
    $this->getJson($history.'?to=2026-06-08')->assertOk()->assertJsonCount(3, 'data.entries');
    $this->getJson($history.'?type=transfer')->assertOk()->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.recorder_name', $this->manager->name)
        ->assertJsonPath('data.entries.0.approver_name', null);
    $this->actingAs($otherOwner)->getJson($history)->assertOk()->assertJsonCount(1, 'data.entries');
});
