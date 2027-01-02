<?php

declare(strict_types=1);

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\ThirteenthMonthEntry;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Trip\Models\Trip;
use Database\Seeders\ChartOfAccountsSeeder;

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2027, 1, 2));
    app(CompanyProvisioner::class)->provision($this->company);
    $this->seed(ChartOfAccountsSeeder::class);
    $this->actingAs(User::factory()->create(['role' => 'accountant']));
    $this->person = Employee::create([
        'employee_no' => 'EMP-999', 'first_name' => 'Ana', 'last_name' => 'Cruz',
        'position' => 'Office Staff', 'contact' => '0917 555 0199', 'hired_on' => '2026-01-02', 'status' => 'active',
    ]);
    $this->url = '/api/v1/payroll/thirteenth-month/2026';
    $this->postUrl = $this->url.'/'.$this->person->id;
    $this->addBasic = function (int $amount, string $status = 'approved', string $scope = 'office', string $end = '2026-06-30', ?string $start = null) {
        $run = PayRun::create([
            'reference' => 'PAY-'.(PayRun::count() + 1), 'scope' => $scope, 'status' => $status,
            'period_start' => $start ?? $end, 'period_end' => $end, 'pay_date' => '2027-01-06',
        ]);

        return $run->lines()->create([
            'employee_id' => $this->person->id, 'name' => 'Ana Cruz', 'employee_no' => 'EMP-999',
            'basic_cents' => $amount, 'allowance_cents' => 80000, 'overtime_cents' => 50000,
            'pay_basis' => $scope === 'crew' ? 'per_trip' : 'monthly',
        ]);
    };
    $this->review = [
        'action' => 'review', 'basic_cents' => 1200000, 'eligible' => true, 'version' => null,
        'adjustment_cents' => 0, 'outside_cents' => 0,
    ];
    $this->payment = [
        'action' => 'pay', 'gross_cents' => 100000, 'withheld_cents' => 5000, 'basic_cents' => 1200000,
        'funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational', 'version' => null,
    ];
});

it('combines office and crew basic pay by earnings year including separated employees and separates drafts', function (): void {
    ($this->addBasic)(1200000);
    ($this->addBasic)(240001, 'paid', 'crew', '2026-12-25');
    ($this->addBasic)(90000, 'draft', 'office', '2026-09-30');
    ($this->addBasic)(600000, 'paid', 'office', '2027-01-01');
    $this->person->delete();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.employees.0.active', false)
        ->assertJsonPath('data.employees.0.basic_cents', 1440001)
        ->assertJsonPath('data.employees.0.draft_cents', 90000)
        ->assertJsonPath('data.employees.0.balance_cents', 120001);
});

it('records outside amounts without touching funds and requires documented reviews', function (): void {
    $review = [...$this->review, 'basic_cents' => 0, 'adjustment_cents' => 1200000, 'outside_cents' => 25000];
    $this->postJson($this->postUrl, $review)->assertUnprocessable();
    $this->postJson($this->postUrl, [...$review, 'note' => 'Previous payroll and advance'])->assertOk()
        ->assertJsonPath('data.balance_cents', 75000);
    $this->assertDatabaseCount('company_cash_flow_movements', 0);
});

it('posts the reviewed balance once with withholding and reopens only the difference after later earnings', function (): void {
    $this->fundCashFlow(cashOnHand: 200000);
    ($this->addBasic)(1200000);
    $this->postJson($this->postUrl, $this->payment)->assertUnprocessable();
    $version = $this->postJson($this->postUrl, $this->review)->assertOk()->json('data.version');
    $pay = [...$this->payment, 'version' => $version];
    $this->postJson($this->postUrl, $pay)->assertOk()->assertJsonPath('data.balance_cents', 0);
    $this->postJson($this->postUrl, $pay)->assertConflict();
    $this->assertDatabaseHas('company_cash_flow_movements', ['kind' => 'thirteenth_month_pay', 'cash_on_hand_cents' => -95000]);
    $this->assertDatabaseCount('company_cash_flow_movements', 1);
    $entry = JournalEntry::where('source_type', ThirteenthMonthEntry::class)->sole();
    expect($entry->lines->sum('debit_cents'))->toBe(100000)
        ->and($entry->lines->pluck('credit_cents')->sort()->values()->all())->toBe([0, 5000, 95000]);
    ($this->addBasic)(120000, 'paid', 'crew', '2026-07-31');
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.employees.0.balance_cents', 10000)
        ->assertJsonPath('data.employees.0.reviewed', false);
});

it('shares wage expense between crew and office and keeps COOP reserved for advances', function (): void {
    $this->fundCashFlow(cashOnHand: 200000);
    ($this->addBasic)(300000);
    ($this->addBasic)(900000, 'paid', 'crew', '2026-10-25');
    $version = $this->postJson($this->postUrl, $this->review)->assertOk()->json('data.version');
    $payment = [...$this->payment, 'version' => $version, 'withheld_cents' => 0];
    $this->postJson($this->postUrl, [...$payment, 'funding_source' => 'coop'])->assertUnprocessable();
    $this->postJson($this->postUrl, $payment)->assertOk();
    $lines = JournalEntry::where('source_type', ThirteenthMonthEntry::class)->sole()->lines->keyBy('account.code');
    expect($lines['5020']->debit_cents)->toBe(75000)
        ->and($lines['5200']->debit_cents)->toBe(25000)
        ->and($lines['1010']->credit_cents)->toBe(100000);
});

it('blocks stale figures, missing eligibility and insufficient funds atomically', function (): void {
    ($this->addBasic)(1200000);
    $this->postJson($this->postUrl, [...$this->review, 'eligible' => false])->assertUnprocessable();
    $this->postJson($this->postUrl, [...$this->review, 'basic_cents' => 42])->assertConflict();
    $version = $this->postJson($this->postUrl, $this->review)->assertOk()->json('data.version');
    $this->postJson($this->postUrl, [...$this->payment, 'version' => $version])->assertUnprocessable();
    expect(ThirteenthMonthEntry::count())->toBe(1);
    $this->assertDatabaseCount('company_cash_flow_movements', 0);
});

it('splits reconciled crew pay by Philippine trip date even on later runs', function (string $start, string $end): void {
    $line = ($this->addBasic)(120000, 'paid', 'crew', $end, $start);
    foreach ([80000 => '2026-12-31 07:00:00', 40000 => '2026-12-31 17:00:00'] as $amount => $date) {
        $trip = Trip::create([
            'reference' => 'TRIP-'.$amount, 'origin' => 'Davao City', 'destination' => 'Tagum City',
            'cargo' => 'Assorted', 'weight_kg' => 2000, 'status' => 'delivered', 'scheduled_at' => $date,
        ]);
        $line->tripLinks()->create(['trip_id' => $trip->id, 'employee_id' => $this->person->id, 'seat' => 'driver', 'salary_cents' => $amount]);
    }
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.employees.0.basic_cents', 80000);
    $this->getJson('/api/v1/payroll/thirteenth-month/2027')->assertOk()->assertJsonPath('data.employees.0.basic_cents', 40000);
})->with([['2026-12-26', '2027-01-05'], ['2027-01-06', '2027-01-15']]);

it('flags unsplittable year-end cutoffs and counts the pay only once', function (): void {
    ($this->addBasic)(1200000, 'approved', 'crew', '2027-01-05', '2026-12-26');
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.employees.0.basic_cents', 0)
        ->assertJsonPath('data.employees.0.periods.0.split', 'review');
    $this->getJson('/api/v1/payroll/thirteenth-month/2027')->assertOk()->assertJsonPath('data.employees.0.basic_cents', 1200000);
});

it('protects payroll data and rejects future years', function (): void {
    $this->getJson('/api/v1/payroll/thirteenth-month/2028')->assertUnprocessable();
    $this->actingAs(User::factory()->create(['role' => 'driver']));
    $this->getJson($this->url)->assertForbidden();
    $this->postJson($this->postUrl, $this->review)->assertForbidden();
});
