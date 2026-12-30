<?php

declare(strict_types=1);

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\BillingCutoffReminders;
use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Models\NotificationItem;
use App\Domain\Trip\Models\Trip;
use Illuminate\Support\Carbon;

it('notifies billing staff once each Manila billing day while invoices are awaiting billing', function (): void {
    $accountant = User::factory()->create(['role' => 'accountant']);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $other = $this->makeCompany('Other billing company');
    $otherAccountant = $this->asCompany($other, fn () => User::factory()->create(['role' => 'accountant']));
    $trip = Trip::create([
        'origin' => 'Cagayan de Oro', 'destination' => 'Butuan', 'cargo' => 'Produce', 'weight_kg' => 100,
        'scheduled_at' => '2026-11-15 03:00:00', 'status' => 'delivered',
    ]);
    $invoice = Invoice::create([
        'trip_id' => $trip->id, 'direction' => 'receivable', 'status' => 'pending',
        'amount_cents' => 100_000, 'currency' => 'PHP', 'issued_at' => '2026-11-15', 'due_at' => '2026-12-10',
    ]);
    $path = '/api/v1/notifications';

    $this->travelTo(Carbon::parse('2026-11-16 15:59:00', 'UTC'));
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    expect(NotificationItem::acrossCompanies()->count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-11-17 01:00:00', 'UTC'));
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    $id = $this->actingAs($accountant)->getJson($path)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.title', 'Billing window is open')
        ->assertJsonPath('data.0.action_url', '/billing?cutoff=2026-11-06')
        ->assertJsonPath('data.0.detail', '1 trip invoice is awaiting billing for Nov 6, 2026 to Nov 15, 2026. Billing closes Nov 18, 2026 (Manila time).')
        ->json('data.0.id');
    $this->actingAs($dispatcher)->getJson($path)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("$path/$id/read")->assertNotFound();
    $this->actingAs($otherAccountant)->getJson($path)->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($accountant)->postJson("$path/$id/read")->assertOk()->assertJsonPath('data.read', true);
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.unread', 0);

    $this->travelTo(Carbon::parse('2026-11-18 01:00:00', 'UTC'));
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    $this->getJson($path)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.title', 'Billing due today');

    $this->travelTo(Carbon::parse('2026-11-27 01:00:00', 'UTC'));
    $trip->update(['scheduled_at' => '2026-11-25 03:00:00']);
    $invoice->update(['billed_at' => now()]);
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    $this->getJson($path)->assertOk()->assertJsonCount(2, 'data');
});

it('links the year-end reminder to CDI CDO and keeps other customer cutoffs intact', function (): void {
    $accountant = User::factory()->create(['role' => 'accountant']);
    $cdo = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Billing']);
    foreach ([[$cdo->id, '2026-12-31'], [$cdo->id, '2027-01-01'], [null, '2026-12-31']] as [$customerId, $date]) {
        $trip = Trip::create([
            'origin' => 'Cagayan de Oro', 'destination' => 'Butuan', 'cargo' => 'Produce', 'weight_kg' => 100,
            'customer_id' => $customerId, 'scheduled_at' => $date.' 03:00:00', 'status' => 'delivered',
        ]);
        Invoice::create([
            'trip_id' => $trip->id, 'customer_id' => $customerId, 'direction' => 'receivable', 'status' => 'pending',
            'amount_cents' => 100_000, 'currency' => 'PHP', 'issued_at' => $date, 'due_at' => '2027-01-19',
        ]);
    }

    $this->travelTo(Carbon::parse('2027-01-02 01:00:00', 'UTC'));
    $this->artisan('cargo:billing-reminders')->assertSuccessful();
    $this->actingAs($accountant)->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.action_url', '/billing?cutoff=2026-12-26&customer_id='.$cdo->id);

    $events = collect(app(BillingCutoffReminders::class)->forDay('2027-01-07'))->keyBy('start');
    expect($events)->toHaveCount(2)
        ->and($events['2026-12-26'])->toMatchArray(['end' => '2027-01-05', 'invoice_count' => 1])
        ->and($events['2027-01-01'])->toMatchArray(['end' => '2027-01-05', 'invoice_count' => 1, 'customer_id' => $cdo->id]);
});
