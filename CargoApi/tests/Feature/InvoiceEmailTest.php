<?php

declare(strict_types=1);

use App\Domain\Billing\Jobs\SendInvoiceEmail;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\InvoiceEmailDelivery;
use App\Domain\Billing\Services\InvoiceEmailService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Printing\Support\Format;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(CompanyProvisioner::class)->provision($this->company);
    $this->admin = User::factory()->create(['role' => Role::Administrator, 'developer_access' => true]);
    $this->sender = ['invoice_sender_email' => 'billing@example.com', 'invoice_sender_name' => 'Billing Desk'];
    $this->invoice = function (string $contact, ?Customer $customer = null, ?string $date = null): Invoice {
        $customer ??= Customer::create(['name' => 'Customer for email', 'contact' => $contact]);
        $trip = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            'origin' => 'CDO', 'destination' => 'Warehouse', 'cargo' => 'Supplies',
            'customer_id' => $customer->id, 'weight_kg' => 100, 'price_cents' => 125_000,
            'scheduled_at' => $date ?? now()->subDay()->toIso8601String(), 'delivered_at' => $date, 'status' => 'delivered',
        ])->assertCreated()->json('data.id');

        return Invoice::query()->where('trip_id', $trip)->sole();
    };
    $this->bill = fn (Invoice $invoice, array $extra = []) => $this->postJson('/api/v1/billing/trip-status', [
        'action' => 'billed', 'invoice_ids' => [$invoice->id], ...$extra,
    ]);
});

it('reopens only the confirmed customer cutoff and protects paid invoices', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    $first = ($this->invoice)('a@example.com', date: '2026-12-18T10:00:00+08:00');
    $second = ($this->invoice)('a@example.com', $first->customer, '2026-12-20T10:00:00+08:00');
    $later = ($this->invoice)('a@example.com', $first->customer, '2026-12-26T10:00:00+08:00');
    $other = ($this->invoice)('b@example.com', date: '2026-12-18T10:00:00+08:00');
    $ids = [$first->id, $second->id];
    ($this->bill)($first, ['invoice_ids' => [...$ids, $later->id, $other->id]])->assertNoContent();
    $url = '/api/v1/billing/revert-cutoff';
    $payload = ['customer_id' => $first->customer_id, 'cutoff' => '2026-12-16', 'invoice_ids' => $ids];
    $this->postJson($url, [...$payload, 'invoice_ids' => [$first->id]])->assertConflict();
    $this->postJson($url, $payload)->assertNoContent();
    expect($first->refresh()->tripBillingStatus())->toBe('pending')
        ->and($first->billing_number)->toBeNull()
        ->and($second->refresh()->tripBillingStatus())->toBe('pending')
        ->and($later->refresh()->tripBillingStatus())->toBe('billed')
        ->and($other->refresh()->tripBillingStatus())->toBe('billed');
    $this->patchJson("/api/v1/trips/{$first->trip_id}", [
        'destination' => 'Updated warehouse', 'price_cents' => 135_000,
    ])->assertOk()->assertJsonPath('data.destination', 'Updated warehouse')->assertJsonPath('data.status', 'delivered');
    expect($first->refresh()->tripBillingStatus())->toBe('pending')
        ->and($first->taxBaseCents())->toBe(135_000);
    ($this->bill)($first, ['invoice_ids' => $ids])->assertNoContent();
    $this->postJson('/api/v1/billing/trip-status', ['invoice_ids' => [$second->id], 'action' => 'paid', 'method' => 'cash'])->assertNoContent();
    $this->postJson($url, $payload)->assertUnprocessable();
    expect($first->refresh()->tripBillingStatus())->toBe('billed')
        ->and($second->refresh()->tripBillingStatus())->toBe('paid');
});

it('sends one combined PDF per customer and cutoff in a billing selection', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    Http::fake([config('services.invoice_email.webhook_url') => Http::response(['status' => 'sent'])]);
    $this->travelTo(now()->setDate(2026, 12, 10));
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', [...$this->sender, 'next_billing_number' => 37])
        ->assertOk()->assertJsonPath('data.next_billing_number', 37);
    $address = 'customer@example.com';
    $first = ($this->invoice)($address, date: '2026-12-01T10:00:00+08:00');
    $second = ($this->invoice)($address, $first->customer, '2026-12-02T10:00:00+08:00');
    $otherCutoff = ($this->invoice)($address, $first->customer, '2026-12-06T10:00:00+08:00');
    $otherCustomer = ($this->invoice)($address, date: '2026-12-01T10:00:00+08:00');
    $payload = ['invoice_ids' => [$first->id, $second->id, $otherCutoff->id, $otherCustomer->id]];
    $payload['billing_numbers'] = [$first->id => '037', $second->id => '037', $otherCutoff->id => '038', $otherCustomer->id => '039'];
    ($this->bill)($first, [...$payload, 'billing_numbers' => [...$payload['billing_numbers'], $otherCustomer->id => '0037']])
        ->assertUnprocessable();
    expect($first->refresh()->billed_at)->toBeNull();
    ($this->bill)($first, [...$payload, 'download_sheet' => true])
        ->assertOk()->assertDownload('billing-invoices-037-to-039.pdf');
    ($this->bill)($first, $payload)->assertNoContent();
    $reprint = $this->postJson('/api/v1/billing/reprint.pdf', [
        'invoice_ids' => [$second->id], 'format' => 'billing-sheet',
    ])->assertOk()->assertDownload('billing-invoice-037.pdf');
    expect($reprint->getContent())->toStartWith('%PDF-');
    Bus::assertDispatchedTimes(SendInvoiceEmail::class, 3);

    $deliveries = InvoiceEmailDelivery::query()->get();
    $group = $deliveries->sole(fn (InvoiceEmailDelivery $delivery): bool => count($delivery->invoiceIds()) === 2);
    expect($group->invoiceIds())->toBe([$first->id, $second->id])
        ->and($group->billing_number)->toBe('037')
        ->and($second->refresh()->billing_number)->toBe('037')
        ->and($deliveries->pluck('billing_number')->sort()->values()->all())->toBe(['037', '038', '039'])
        ->and($group->document['billing_sheet_html'])->toContain('<strong>Invoice number</strong> 037', '2026-12-01', '2026-12-02')
        ->not->toContain($first->number, $second->number, '2026-12-06');
    $this->getJson('/api/v1/automation/invoice-email')->assertOk()->assertJsonPath('data.next_billing_number', 40);
    $this->putJson('/api/v1/automation/invoice-email', [...$this->sender, 'next_billing_number' => 37])
        ->assertUnprocessable()->assertJsonValidationErrors('next_billing_number');
    $job = new SendInvoiceEmail($this->company->id, $group->id);
    app()->call([$job, 'handle']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['invoice_numbers'] === [$first->number, $second->number]
        && $request['invoice_ids'] === [$first->id, $second->id]
        && $request['invoice_number'] === '037'
        && $request['subject'] === 'Billing sheet for invoice 037'
        && str_contains($request['message'], 'invoice 037')
        && $request['attachment']['filename'] === 'billing-sheet-037.pdf'
        && str_starts_with(base64_decode($request['attachment']['base64'], true), '%PDF'));
    $this->getJson('/api/v1/billing/email-history?search='.$second->number)->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.invoice_numbers', [$first->number, $second->number])
        ->assertJsonPath('data.0.status', 'sent');
});

it('downloads the full cutoff as billing sheets without changing its invoices or emails', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    $this->travelTo(now()->setDate(2026, 12, 10));
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();

    $address = 'customer@example.com';
    $first = ($this->invoice)($address, date: '2026-11-25T16:00:00Z');
    $second = ($this->invoice)($address, $first->customer, '2026-12-01T02:00:00Z');
    $second->trip->deliveryLog()->update(['delivered_at' => null]);
    $paid = ($this->invoice)($address, date: '2026-12-04T02:00:00Z');
    $pending = ($this->invoice)($address, $first->customer, '2026-12-05T15:59:59Z');
    $nextCutoff = ($this->invoice)($address, $first->customer, '2026-12-05T16:00:00Z');
    $nextCutoff->trip->update(['scheduled_at' => '2026-12-05 01:00:00']);
    $cancelled = ($this->invoice)($address, $first->customer, '2026-12-03T02:00:00Z');
    $cancelled->update(['status' => 'cancelled']);

    ($this->bill)($first, ['invoice_ids' => [$first->id, $second->id, $paid->id]])->assertNoContent();
    $this->postJson('/api/v1/billing/trip-status', [
        'action' => 'paid', 'invoice_ids' => [$paid->id], 'method' => 'cash',
    ])->assertNoContent();

    $sections = [];
    View::composer('pdf.billing-sheet', static function ($view) use (&$sections): void {
        $sections = $view->getData()['sections']->map(static fn (array $section): array => [
            'invoices' => $section['rows']->pluck('invoice.id')->all(),
            'pending' => $section['rows']->first()['pending'],
            'vat' => $section['vat_cents'],
        ])->all();
    });

    $url = '/api/v1/billing/cutoff.pdf?cutoff=2026-11-26';
    $response = $this->getJson($url)->assertOk()->assertDownload('billing-cutoff-2026-11-26-to-2026-12-05.pdf');
    expect($response->getContent())->toStartWith('%PDF-')
        ->and($sections)->toBe([
            ['invoices' => [$first->id, $second->id], 'pending' => false, 'vat' => 30_000],
            ['invoices' => [$paid->id], 'pending' => false, 'vat' => 15_000],
            ['invoices' => [$pending->id], 'pending' => true, 'vat' => 15_000],
        ])
        ->and($pending->refresh()->tripBillingStatus())->toBe('pending')
        ->and($pending->vat_cents)->toBe(0)
        ->and(InvoiceEmailDelivery::query()->count())->toBe(2);
    Bus::assertDispatchedTimes(SendInvoiceEmail::class, 2);
    Http::assertNothingSent();

    $customerId = $first->customer_id;
    $this->getJson($url.'&customer_id='.$customerId)->assertOk();
    expect(collect($sections)->pluck('invoices')->flatten()->all())->toBe([$first->id, $second->id, $pending->id]);
    $this->getJson($url.'&customer_id='.$paid->customer_id)->assertOk();
    expect(collect($sections)->pluck('invoices')->flatten()->all())->toBe([$paid->id]);
    $this->getJson($url.'&customer_id=unassigned')->assertNotFound();
    $this->getJson($url.'&customer_id=')->assertUnprocessable();
    $this->getJson('/api/v1/billing/email-history?customer_id='.$customerId)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.billing_number', $first->refresh()->billing_number);
    $csv = $this->get('/api/v1/billing/export?cutoff=2026-11-26&customer_id='.$customerId)->assertOk()->streamedContent();
    expect($csv)->toContain($first->number, $second->number, $pending->number)
        ->not->toContain($paid->number, $nextCutoff->number);

    $this->getJson('/api/v1/billing/cutoff.pdf?cutoff=all')->assertUnprocessable()->assertJsonValidationErrors('cutoff');
    $other = $this->makeCompany('Other Billing Company');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($otherAdmin)->getJson($url)->assertNotFound();
});

it('downloads complete Safeexpress weeks across a year boundary', function (): void {
    $this->travelTo(now()->setDate(2027, 1, 7));
    $address = 'dispatch@example.com';
    $first = ($this->invoice)($address, date: '2026-12-29T16:00:00Z');
    $last = ($this->invoice)($address, $first->customer, '2027-01-05T15:59:59Z');
    ($this->invoice)($address, $first->customer, '2026-12-29T15:59:59Z');
    ($this->invoice)($address, $first->customer, '2027-01-05T16:00:00Z');
    $first->customer->update(['name' => 'Safe-Express']);
    $ids = [];
    View::composer('pdf.billing-sheet', static function ($view) use (&$ids): void {
        $ids = $view->getData()['sections']->sole()['rows']->pluck('invoice.id')->all();
    });

    $url = '/api/v1/billing/cutoff.pdf?cutoff=2027-01-02';
    foreach ([$url, $url.'&customer_id='.$first->customer_id] as $download) {
        $this->getJson($download)->assertOk();
        expect($ids)->toBe([$first->id, $last->id]);
    }
});

it('queues the downloaded billing sheet layout once and records the confirmed send', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    $url = config('services.invoice_email.webhook_url');
    config(['services.invoice_email.webhook_token' => 'test-token']);
    Http::fake([$url => Http::response(['status' => 'sent'])]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)
        ->assertOk()->assertJsonPath('data.invoice_sender_email', 'billing@example.com')
        ->assertJsonPath('data.next_billing_number', 0)->assertJsonPath('data.minimum_billing_number', 0);
    $invoice = ($this->invoice)('customer@example.com');
    $customerUrl = '/api/v1/customers/'.$invoice->customer_id;
    $this->patchJson($customerUrl, ['billing_cc_emails' => 'valid@example.com, broken'])->assertUnprocessable();
    $this->patchJson($customerUrl, ['billing_cc_emails' => "\"Smith, Jane\" <jane@example.com>,\naccounts@example.com; Jane <jane@example.com>, customer@example.com"])
        ->assertOk()->assertJsonPath('data.billing_cc_emails', ['jane@example.com', 'accounts@example.com', 'customer@example.com']);
    ($this->bill)($invoice, ['download_sheet' => true, 'billing_numbers' => [$invoice->id => '000']])->assertOk()->assertDownload('billing-invoice-000.pdf');
    ($this->bill)($invoice)->assertNoContent();
    Bus::assertDispatchedTimes(SendInvoiceEmail::class, 1);

    $delivery = InvoiceEmailDelivery::query()->sole();
    expect($delivery->document['billing_sheet_html'])->toContain(
        'TRIP BILLING', 'Store description', 'Less 2% of subtotal before VAT', '<strong>Invoice number</strong> 000',
    );
    $job = new SendInvoiceEmail($this->company->id, $delivery->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer test-token')
        && $request->hasHeader('Idempotency-Key', $delivery->id)
        && $request['event'] === 'invoice.billed'
        && $request['invoice_number'] === '000'
        && $request['billing_number'] === '000'
        && $request['to'] === 'customer@example.com'
        && $request['cc'] === ['jane@example.com', 'accounts@example.com']
        && $request['from'] === 'billing@example.com'
        && $request['from_name'] === 'Billing Desk'
        && str_starts_with($request['message'], "Hello Customer for email,\n\n")
        && str_contains($request['message'], 'invoice 000')
        && str_contains($request['message'], 'Billing cutoff: ')
        && str_contains($request['message'], Format::date($request['billing_cutoff']['end']))
        && $request['subject'] === 'Billing sheet for invoice 000'
        && $request['attachment']['filename'] === 'billing-sheet-000.pdf'
        && str_starts_with(base64_decode($request['attachment']['base64'], true), '%PDF'));

    $this->getJson('/api/v1/billing/email-history?search=customer%40example.com')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'sent')
        ->assertJsonPath('data.0.triggered_by', $this->admin->id)->assertJsonMissingPath('data.0.document');
    expect($delivery->refresh()->document)->toBeNull();

    $this->putJson('/api/v1/automation/invoice-email', [...$this->sender, 'next_billing_number' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('next_billing_number');
    $this->putJson('/api/v1/automation/invoice-email', [...$this->sender, 'next_billing_number' => null])
        ->assertOk()->assertJsonPath('data.next_billing_number', 1)->assertJsonPath('data.minimum_billing_number', 1);

    $other = $this->makeCompany('Other Company');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator, 'developer_access' => true]));
    $this->actingAs($otherAdmin)->getJson('/api/v1/billing/email-history')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/automation/invoice-email')->assertOk()->assertJsonPath('data.invoice_sender_email', null);
});

it('accepts zero or a blank starting number before any billing invoice is issued', function (): void {
    $this->actingAs($this->admin);
    foreach ([37, 0, 38, null] as $number) {
        $this->putJson('/api/v1/automation/invoice-email', [...$this->sender, 'next_billing_number' => $number])
            ->assertOk()->assertJsonPath('data.next_billing_number', $number ?? 0)
            ->assertJsonPath('data.minimum_billing_number', 0);
    }
});

it('records missing email configuration without contacting the webhook', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    $noSender = ($this->invoice)('customer@example.com');
    ($this->bill)($noSender)->assertNoContent();
    $this->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    $noRecipient = ($this->invoice)('09170000000');
    ($this->bill)($noRecipient)->assertNoContent();

    Bus::assertNotDispatched(SendInvoiceEmail::class);
    $this->getJson('/api/v1/billing/email-history')->assertOk()
        ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.status', 'skipped')
        ->assertJsonPath('data.0.detail', 'Add a billing email in Customer Management.')
        ->assertJsonPath('data.1.detail', 'Invoice sender is not configured in Development.');
});

it('retries a skipped invoice once the customer billing address is saved', function (): void {
    Http::fake([config('services.invoice_email.webhook_url') => Http::response(['status' => 'sent'])]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    $invoice = ($this->invoice)('09170000000');
    ($this->bill)($invoice)->assertNoContent();
    $original = InvoiceEmailDelivery::query()->sole();
    $retry = "/api/v1/billing/email-history/{$original->id}/retry";

    $this->getJson('/api/v1/billing/email-history')->assertOk()->assertJsonPath('data.0.can_retry', true);
    $this->postJson($retry)->assertUnprocessable()->assertJsonPath('message', 'Add a billing email in Customer Management.');
    Http::assertNothingSent();
    $this->patchJson("/api/v1/customers/{$invoice->customer_id}", ['billing_email' => 'accounts@example.com'])
        ->assertOk()->assertJsonPath('data.billing_email', 'accounts@example.com')->assertJsonPath('data.contact', '09170000000');
    $this->postJson($retry)->assertAccepted()->assertJsonPath('data.recipient_email', 'accounts@example.com');
    $this->postJson($retry)->assertConflict();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['to'] === 'accounts@example.com');
    $this->getJson('/api/v1/billing/email-history')->assertOk()
        ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.status', 'sent')
        ->assertJsonPath('data.1.status', 'skipped')->assertJsonPath('data.1.can_retry', false);
});

it('retries a skipped group as one email', function (): void {
    Http::fake([config('services.invoice_email.webhook_url') => Http::response(['status' => 'sent'])]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    $first = ($this->invoice)('09170000000');
    $second = ($this->invoice)('09170000000', $first->customer);
    ($this->bill)($first, ['invoice_ids' => [$first->id, $second->id]])->assertNoContent();
    $previous = InvoiceEmailDelivery::query()->sole();
    expect($previous->invoiceIds())->toBe([$first->id, $second->id]);

    $this->patchJson("/api/v1/customers/{$first->customer_id}", ['billing_email' => 'accounts@example.com'])->assertOk();
    $retry = "/api/v1/billing/email-history/{$previous->id}/retry";
    $this->postJson($retry)->assertAccepted()->assertJsonPath('data.invoice_ids', [$first->id, $second->id])
        ->assertJsonPath('data.billing_number', $previous->billing_number);
    $this->postJson($retry)->assertConflict();
    Http::assertSentCount(1);
});

it('distinguishes webhook acceptance from a confirmed send and records failures', function (int $code, string $status): void {
    Http::fake([config('services.invoice_email.webhook_url') => Http::response(['message' => 'Workflow was started'], $code)]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    ($this->bill)(($this->invoice)('customer@example.com'))->assertNoContent();

    $this->getJson('/api/v1/billing/email-history')->assertOk()
        ->assertJsonPath('data.0.status', $status)->assertJsonPath('data.0.http_status', $code);
    Http::assertSentCount(1);
})->with([[200, 'forwarded'], [401, 'failed'], [404, 'failed'], [500, 'unconfirmed']]);

it('sends a retry to a recipient approved for that invoice only', function (): void {
    Http::fake([config('services.invoice_email.webhook_url') => Http::response(['status' => 'sent'])]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    $invoice = ($this->invoice)('09170000000');
    ($this->bill)($invoice)->assertNoContent();

    $this->asCompany($this->company->refresh(), function (): void {
        app(InvoiceEmailService::class)->retry(InvoiceEmailDelivery::query()->sole(), null, 'approved@example.com');
        expect(InvoiceEmailDelivery::query()->latest('id')->firstOrFail()->status)->toBe('sent');
    });
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['to'] === 'approved@example.com');
    expect($invoice->customer->refresh()->billing_email)->toBeNull();
});

it('rolls back the email transaction with the billed invoices when a batch fails', function (): void {
    Bus::fake([SendInvoiceEmail::class]);
    $this->actingAs($this->admin)->putJson('/api/v1/automation/invoice-email', $this->sender)->assertOk();
    $invoice = ($this->invoice)('customer@example.com');
    $invalid = Invoice::create([
        'direction' => 'payable', 'status' => 'pending', 'amount_cents' => 100,
        'issued_at' => now()->toDateString(), 'due_at' => now()->toDateString(),
    ]);

    ($this->bill)($invoice, ['invoice_ids' => [$invoice->id, $invalid->id]])->assertUnprocessable();
    expect($invoice->refresh()->billed_at)->toBeNull()->and(InvoiceEmailDelivery::query()->count())->toBe(0);
    Bus::assertNotDispatched(SendInvoiceEmail::class);
});
