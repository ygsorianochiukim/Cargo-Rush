<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollDiscordAlert;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    app(CompanyProvisioner::class)->provision($this->company);
    $this->admin = User::create([
        'name' => 'Payroll Admin', 'email' => 'noon-payroll@test.test',
        'password' => 'password', 'role' => 'administrator',
    ]);
    $this->hrChannel = '111111111111111111';
    $this->assistant = app(AssistantService::class);
    $this->assistant->update(['enabled' => true, 'discord_hr_channel_id' => $this->hrChannel]);
});

it('uses a planned pay date override and generates both drafts once at their due date', function (): void {
    $this->travelTo(Carbon::parse('2026-11-21 12:00', 'Asia/Manila'));
    $this->actingAs($this->admin)->patchJson('/api/v1/company', [
        'payroll_cutoff_days' => [5, 15, 25], 'payroll_release_lag_days' => 3,
        'payroll_pay_dates' => ['2026-11-15' => '2026-11-22'],
        'payroll_auto_drafts' => true,
    ])->assertOk()
        ->assertJsonPath('data.payroll_calendar.example_periods.1.release_on', '2026-11-22');

    $this->postJson('/api/v1/employees', [
        'first_name' => 'Elena', 'last_name' => 'Bautista',
        'position' => 'Office Staff', 'hired_on' => '2026-01-05', 'amount_cents' => 3_000_000, 'contact' => '0917 555 0101',
    ])->assertCreated();
    $crew = $this->postJson('/api/v1/drivers', [
        'role' => 'driver', 'employment' => 'company', 'name' => 'Marco Villanueva',
        'birth_date' => '1990-05-17',
        'contact' => '0917 555 0102', 'licence_no' => 'N01-23-456789', 'licence_expiry' => '2029-08-31',
    ])->assertCreated()->json('data');
    payContract(Employee::findOrFail($crew['employee_id']), 'monthly', 2_400_000, '2026-01-05');

    $this->artisan('cargo:payroll-drafts')->assertSuccessful();
    expect(PayRun::count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-11-22 12:00', 'Asia/Manila'));
    $this->artisan('cargo:payroll-drafts')->assertSuccessful();
    $this->artisan('cargo:payroll-drafts')->assertSuccessful();
    $runs = PayRun::with('lines')->get()->keyBy(fn (PayRun $run) => $run->scope()->value);
    expect($runs)->toHaveCount(2)
        ->and($runs->pluck('status')->unique()->all())->toBe(['draft'])
        ->and($runs['crew']->pay_date->toDateString())->toBe('2026-11-22')
        ->and($runs['office']->lines->pluck('name')->all())->toBe(['Elena Bautista'])
        ->and($runs['crew']->lines->pluck('name')->all())->toBe(['Marco Villanueva'])
        ->and(PayrollDiscordAlert::count())->toBe(2);

    $this->getJson('/api/v1/assistant/payroll-alerts?channel_id='.$this->hrChannel)->assertForbidden();
    $token = $this->assistant->issueToken();
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/assistant/payroll-alerts?channel_id=222222222222222222')->assertForbidden();
    $items = $this->getJson('/api/v1/assistant/payroll-alerts?channel_id='.$this->hrChannel)
        ->assertOk()->assertJsonCount(2, 'data')->json('data');
    $office = collect($items)->firstWhere('scope', 'office');
    expect($office['run_id'])->toBe($runs['office']->id);
    $review = '/api/v1/assistant/payroll-alerts/review?channel_id=';
    $this->getJson($review.$this->hrChannel.'&run_id='.$office['run_id'])->assertOk()
        ->assertJsonPath('data.net_cents', $runs['office']->netCents())->assertJsonMissingPath('data.payments');
    $this->getJson($review.'222222222222222222&run_id='.$office['run_id'])->assertForbidden();
    expect($office['payments'][0])->toBe(['name' => 'Elena Bautista', 'net_cents' => $runs['office']->netCents()])
        ->and($office['total_cost_cents'])->toBe($runs['office']->grossCents() + $runs['office']->employerContributionsCents()['total']);
    $this->postJson("/api/v1/assistant/payroll-alerts/{$office['id']}/delivered", ['channel_id' => $this->hrChannel])
        ->assertNoContent();
    $this->getJson('/api/v1/assistant/payroll-alerts?channel_id='.$this->hrChannel)
        ->assertOk()->assertJsonCount(1, 'data');

    $crewAlert = collect($items)->firstWhere('scope', 'crew');
    $this->postJson("/api/v1/assistant/payroll-alerts/{$crewAlert['id']}/delivered", ['channel_id' => $this->hrChannel])
        ->assertNoContent();
    $this->app['auth']->forgetGuards();

    $this->actingAs($this->admin)->getJson('/api/v1/finance/payables')->assertOk()
        ->assertJsonCount(2, 'data.payroll_drafts');
    foreach ($runs as $run) {
        $this->postJson("/api/v1/payroll/{$run->id}/approve")->assertOk();
    }
    $this->getJson('/api/v1/finance/payables')->assertOk()
        ->assertJsonCount(0, 'data.payroll_drafts')
        ->assertJsonPath('data.total_cents', $runs->sum(fn (PayRun $run) => $run->netCents()));
    $this->fundCashFlow(cashOnHand: $runs->sum(fn (PayRun $run) => $run->netCents()));
    foreach ($runs as $run) {
        $this->postJson("/api/v1/payroll/{$run->id}/pay", ['funding_source' => 'cash_on_hand', 'budget_subcategory' => 'Operational'])->assertOk()->assertJsonPath('data.status', 'paid');
    }
    $this->getJson('/api/v1/expenses/report?from=2026-11-22&to=2026-11-22')->assertOk()
        ->assertJsonCount(2, 'data.payroll_audit.runs')
        ->assertJsonPath('data.payroll_audit.runs.0.paid_date', '2026-11-22')
        ->assertJsonPath('data.payroll_audit.runs.1.paid_date', '2026-11-22');
    $this->app['auth']->forgetGuards();

    $remaining = $this->withToken($token)->getJson('/api/v1/assistant/payroll-alerts?channel_id='.$this->hrChannel)
        ->assertOk()->assertJsonCount(4, 'data')->json('data');
    foreach (['office', 'crew'] as $scope) {
        $events = collect($remaining)->where('scope', $scope)->keyBy('event');
        expect($events->keys()->sort()->values()->all())->toBe(['approved', 'paid'])
            ->and($events['paid']['paid_date'])->toBe('2026-11-22');
    }
});

it('reviews current finance payroll runs privately from the first cutoff without showing employee rows', function (): void {
    $channel = '222222222222222222';
    $this->assistant->update(['discord_finance_actions' => true, 'discord_budget_channel_id' => $channel]);
    foreach (['2026-11-26', '2026-12-06', '2026-12-16'] as $start) {
        $date = Carbon::parse($start)->addDays(9);
        $run = PayRun::create(['period_start' => $start, 'period_end' => $date, 'pay_date' => $date, 'status' => 'draft']);
    }
    $url = '/api/v1/assistant/payroll-alerts/review?channel_id='.$channel;
    $this->withToken($this->assistant->issueToken())->getJson($url.'&index=1')->assertOk()
        ->assertJsonPath('data.count', 2)->assertJsonPath('data.run_id', $run->id)
        ->assertJsonMissingPath('data.payments');
    $this->getJson($url.'&run_id='.$run->id)->assertForbidden();
    $this->getJson('/api/v1/assistant/payroll-alerts?channel_id='.$channel)->assertForbidden();
});

it('validates date overrides and can clear them to use the normal delay', function (): void {
    $this->actingAs($this->admin)->patchJson('/api/v1/company', [
        'payroll_cutoff_days' => [15, 31],
        'payroll_pay_dates' => ['2026-11-15' => '2026-11-14'],
    ])->assertUnprocessable()->assertJsonValidationErrors('payroll_pay_dates');
    $this->patchJson('/api/v1/company', [
        'payroll_cutoff_days' => [15, 31], 'payroll_release_lag_days' => 2,
        'payroll_pay_dates' => ['2026-11-15' => '2026-11-20'],
    ])->assertOk();
    $this->patchJson('/api/v1/company', [
        'payroll_pay_dates' => ['2026-11-15' => null],
    ])->assertOk();
    expect($this->company->fresh()->payrollCalendar()->releaseFor(Carbon::parse('2026-11-15'))->toDateString())
        ->toBe('2026-11-17');
});
