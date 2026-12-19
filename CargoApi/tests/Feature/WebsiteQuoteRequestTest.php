<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Identity\Models\User;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\QuotationEmail;
use App\Domain\Shared\Enums\Role;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

it('composes the subject, caption and message without sharing customer data and delivers the saved PDF once', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key']);
    config(['services.marketing.website_quotation_mailer' => 'smtp']);
    $transport = new ArrayTransport;
    Mail::extend('smtp', fn () => $transport);
    $copy = [
        'subject' => 'Your sea freight quotation',
        'caption' => 'Shipment pricing for your review',
        'body' => "Thank you for your inquiry. Please review the attached PDF for your sea freight quotation.\n\nPlease reply with your preferred pickup date.",
    ];
    Http::fake(['https://api.openai.com/*' => Http::response([
        'choices' => [['message' => ['content' => json_encode($copy)]]],
    ])]);
    $lead = MarketingLead::create([
        'channel' => 'website', 'event_key' => hash('sha256', 'QUOTE-sea'),
        'reference' => 'QUOTE-sea', 'website_form' => 'quote', 'contact_name' => 'Ana & Sam',
        'email' => 'ana@example.test', 'phone' => '09171234567',
        'quote_details' => ['fields' => ['Service' => 'Sea Freight', 'Notes' => 'Private customer notes']],
    ]);
    $path = '/api/v1/pricing/quotation-requests/'.$lead->id;
    $this->putJson($path, [
        'revision' => 0, 'lines' => [['label' => 'Freight', 'cents' => 1048848]],
        'vat_inclusive' => true, 'valid_until' => '2027-03-19',
    ])->assertOk();
    $this->postJson($path.'/send', ['revision' => 1])->assertOk()
        ->assertJsonPath('data.sent_email.source', 'ai')
        ->assertJsonPath('data.sent_email.caption', $copy['caption']);
    $this->postJson($path.'/send', ['revision' => 1])->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => json_decode($request['messages'][1]['content'], true)
        === ['service' => 'Sea Freight', 'revised' => false]);
    $message = $transport->messages()->sole()->getOriginalMessage();
    expect($message->getSubject())->toBe('Your sea freight quotation | QUOTE-sea')
        ->and($message->getHtmlBody())->toContain('Dear Ana &amp; Sam,', $copy['caption'], '₱10,488.48', '19 March 2027', 'Please reply')
        ->and($message->getTextBody())->toContain('Dear Ana & Sam,', $copy['body'], '₱10,488.48')
        ->and($message->getAttachments()[0]->getBody())->toStartWith('%PDF');
});

it('keeps a professional fallback when generation fails or returns unsafe copy', function (int $status, string $subject): void {
    AssistantSetting::query()->create(['llm_provider' => 'openai', 'llm_api_key' => 'test-key']);
    Http::fake(['https://api.openai.com/*' => Http::response([
        'choices' => [['message' => ['content' => json_encode([
            'subject' => $subject, 'caption' => 'Shipment terms', 'body' => 'Please review the attached PDF and reply.',
        ])]]],
    ], $status)]);
    $lead = (new MarketingLead)->forceFill([
        'reference' => 'QUOTE-test', 'quote_pricing' => ['total_cents' => 152_000], 'quote_delivery' => ['revision' => 1],
    ]);
    $copy = app(QuotationEmail::class)->compose($lead, ['Service' => 'Trucking']);
    expect($copy['source'])->toBe('template')
        ->and($copy['subject'])->toBe('Updated Trucking quotation | QUOTE-test')
        ->and($copy['total'])->toBe('₱1,520.00')
        ->and($copy['body'])->toContain('revised quotation', 'reply');
})->with([[503, 'Unavailable'], [200, "Quote\r\nBcc: injected@example.test"], [200, 'Offer for PHP 500']]);

it('stores a website request once and sends the saved price revision as a customer PDF', function (): void {
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'website-test-secret',
        'services.marketing.website_quotation_mailer' => 'website_quotations',
        'mail.mailers.website_quotations.from.address' => 'quotes@example.test',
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
    config(['services.marketing.website_quotation_mailer' => 'website_quotations']);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertOk()->assertJsonPath('data.sent_revision', 1);
    $this->postJson("{$inbox}/{$id}/send", ['revision' => 1])->assertOk()->assertJsonPath('data.sent_revision', 1);
    expect($transport->messages())->toHaveCount(1);
    $mail = $transport->messages()->first()->getOriginalMessage();
    expect($mail->getTo()[0]->getAddress())->toBe('ana@example.test')
        ->and($mail->getFrom()[0]->getAddress())->toBe('quotes@example.test')
        ->and($mail->getSubject())->toBe('Freight quotation | QUOTE-example')
        ->and($mail->getTextBody())->toContain('Dear Ana Del Rosario,', '₱10,080.00', 'preferred pickup date')
        ->and($mail->getHtmlBody())->toContain('Your shipment costs and service terms')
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

it('preserves the selected truck and inclusive route lines when staff open a website request', function (): void {
    config([
        'services.marketing.leads_company_id' => $this->company->id,
        'services.marketing.quote_webhook_token' => 'website-test-secret',
    ]);
    $headers = ['Authorization' => 'Bearer website-test-secret'];
    $url = '/api/v1/marketing/webhooks/quote';
    $truck = (string) Str::ulid();
    $request = [
        'quote_reference' => 'QUOTE-route', 'website_form' => 'quote',
        'quote_details' => [
            'fields' => ['Vehicle class' => 'Dry Goods / Small Truck'],
            'estimate_cents' => 162_000, 'truck_size_id' => $truck,
            'route_pricing' => ['lines' => [
                ['label' => 'Starting weight charge · First 15 kg', 'cents' => 150_000],
                ['label' => 'Starting distance charge · First 15 km', 'cents' => 12_000],
            ], 'vat_cents' => 17_357],
        ],
    ];
    $wrong = $request;
    $wrong['quote_details']['estimate_cents']++;
    $this->postJson($url, $wrong, $headers)->assertUnprocessable();
    $id = $this->postJson($url, $request, $headers)->assertOk()->json('data.id');
    expect(MarketingLead::findOrFail($id)->quote_details['truck_size_id'])->toBe($truck);
    $admin = $this->asCompany($this->company, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($admin);
    $this->getJson('/api/v1/pricing/quotation-requests')->assertOk()
        ->assertJsonPath('data.rows.0.initial_pricing.lines', $request['quote_details']['route_pricing']['lines'])
        ->assertJsonPath('data.rows.0.initial_pricing.vat_inclusive', true)
        ->assertJsonPath('data.rows.0.initial_pricing.vat_cents', 17_357)
        ->assertJsonPath('data.rows.0.initial_pricing.total_cents', 162_000);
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
