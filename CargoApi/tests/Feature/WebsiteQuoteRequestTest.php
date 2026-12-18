<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Shared\Enums\Role;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;

it('stores a website request once and sends the saved price revision as a customer PDF', function (): void {
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'website-test-secret',
        'services.marketing.website_quotation_mailer' => 'smtp',
    ]);
    $transport = new ArrayTransport;
    Mail::extend('smtp', fn () => $transport);
    $headers = ['Authorization' => 'Bearer website-test-secret'];
    $webhook = '/api/v1/marketing/webhooks/quote';
    $inbox = '/api/v1/pricing/quotation-requests';
    $inbound = [
        'quote_reference' => 'QUOTE-example', 'website_form' => 'quote', 'contact_name' => 'Ana Del Rosario',
        'email' => 'ana@example.test', 'phone' => '+639171234567',
        'notes' => "Initial estimated amount: PHP 9000.00\n\nFreight: PHP 7500.00\n\nFuel adjustment: PHP 500.00\n\nVAT: PHP 1000.00\n\nCargo: Dry goods",
        'quote_details' => ['fields' => [
            'Company' => 'Trade Foods', 'Cargo' => 'Dry goods', 'Pickup' => 'Cagayan de Oro',
            'Ordered drop-offs' => "Drop-off 1: Manolo Fortich\nDrop-off 2: Malaybalay",
            'AI photo review (unverified)' => 'Internal review text',
        ], 'estimate_cents' => 900_000],
    ];
    $this->postJson($webhook, $inbound)->assertForbidden();
    $id = $this->postJson($webhook, $inbound, $headers)->assertOk()->json('data.id');
    $this->postJson($webhook, $inbound, $headers)->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson($webhook, [
        'quote_reference' => 'CONTACT-example', 'website_form' => 'contact', 'notes' => 'Contact message',
    ], $headers)->assertOk();
    $this->getJson($inbox)->assertUnauthorized();

    $admin = $this->asCompany($this->company, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($admin);
    $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.rows')
        ->assertJsonPath('data.rows.0.fields.Ordered drop-offs', $inbound['quote_details']['fields']['Ordered drop-offs'])
        ->assertJsonPath('data.rows.0.initial_pricing.lines.0.cents', 750_000)
        ->assertJsonPath('data.rows.0.initial_pricing.lines.1.cents', 50_000)
        ->assertJsonPath('data.rows.0.initial_pricing.vat_cents', 100_000)
        ->assertJsonPath('data.rows.0.initial_pricing.total_cents', 900_000);
    $this->getJson($inbox.'?search=missing')->assertOk()->assertJsonCount(0, 'data.rows');
    $this->getJson("{$inbox}/{$id}/document.pdf")->assertConflict();
    $pricing = [
        'revision' => 0, 'lines' => [['label' => 'Freight hauling', 'cents' => 850_000], ['label' => 'Extra drop-off', 'cents' => 50_000]],
        'vat_cents' => 108_000, 'terms' => 'Payment due on delivery.',
    ];
    $this->putJson("{$inbox}/{$id}", $pricing)->assertOk()
        ->assertJsonPath('data.revision', 1)->assertJsonPath('data.pricing.total_cents', 1_008_000);
    $this->putJson("{$inbox}/{$id}", $pricing)->assertConflict();
    $attachment = $this->get("{$inbox}/{$id}/document.pdf")->assertOk()->assertDownload('QUOTE-example-R1.pdf');
    expect($attachment->getContent())->toStartWith('%PDF');

    config(['services.marketing.website_quotation_mailer' => null]);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertServiceUnavailable();
    expect(MarketingLead::findOrFail($id)->quote_delivery)->toBeNull();
    config(['services.marketing.website_quotation_mailer' => 'smtp']);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertOk()->assertJsonPath('data.sent_revision', 1);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertOk()->assertJsonPath('data.sent_revision', 1);
    expect($transport->messages())->toHaveCount(1);
    $mail = $transport->messages()->first()->getOriginalMessage();
    expect($mail->getTo()[0]->getAddress())->toBe('ana@example.test')
        ->and($mail->getAttachments()[0]->getFilename())->toBe('QUOTE-example-R1.pdf')
        ->and($mail->getAttachments()[0]->getBody())->toStartWith('%PDF');

    $this->putJson("{$inbox}/{$id}", [...$pricing, 'revision' => 1])->assertOk()
        ->assertJsonPath('data.revision', 2)->assertJsonPath('data.sent_revision', 1);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertConflict();
    $other = $this->makeCompany('Other freight company');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($otherAdmin)->getJson($inbox)->assertOk()->assertJsonCount(0, 'data.rows');
    $this->getJson("{$inbox}/{$id}/document.pdf")->assertNotFound();
});

it('prefills a historical VAT-inclusive website estimate without charging VAT twice', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    MarketingLead::create([
        'channel' => 'website', 'event_key' => hash('sha256', 'QUOTE-legacy'),
        'reference' => 'QUOTE-legacy', 'website_form' => 'quote',
        'notes' => "Initial estimated amount: PHP 1120.00\n\nFreight: PHP 1120.00\n\nVAT: PHP 120.00\n\nCargo: Dry goods",
    ]);

    $this->getJson('/api/v1/pricing/quotation-requests')->assertOk()
        ->assertJsonPath('data.rows.0.initial_pricing.lines.0.cents', 100_000)
        ->assertJsonPath('data.rows.0.initial_pricing.vat_cents', 12_000)
        ->assertJsonPath('data.rows.0.estimate_cents', 112_000)
        ->assertJsonPath('data.rows.0.pricing', null);
});

it('recalculates the VAT portion of edited VAT-inclusive charges', function (): void {
    $this->company->update(['vat_registered' => true, 'vat_rate_bp' => 1200, 'prices_include_vat' => false]);
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $lead = MarketingLead::create([
        'channel' => 'website', 'event_key' => hash('sha256', 'QUOTE-vat-inclusive'),
        'reference' => 'QUOTE-vat-inclusive', 'website_form' => 'quote',
    ]);
    $path = '/api/v1/pricing/quotation-requests/'.$lead->id;
    $lines = [['label' => 'Freight', 'cents' => 112_000]];

    $this->putJson($path, ['revision' => 0, 'vat_inclusive' => true, 'lines' => $lines])
        ->assertOk()->assertJsonPath('data.vat_rate_bp', 1200)
        ->assertJsonPath('data.pricing.vat_inclusive', true)
        ->assertJsonPath('data.pricing.subtotal_cents', 100_000)
        ->assertJsonPath('data.pricing.vat_cents', 12_000)
        ->assertJsonPath('data.pricing.total_cents', 112_000);

    $this->putJson($path, [
        'revision' => 1, 'vat_inclusive' => true,
        'lines' => [...$lines, ['label' => 'Toll', 'cents' => 22_400]],
        'vat_cents' => 1,
    ])->assertOk()
        ->assertJsonPath('data.pricing.subtotal_cents', 120_000)
        ->assertJsonPath('data.pricing.vat_cents', 14_400)
        ->assertJsonPath('data.pricing.total_cents', 134_400);
});
