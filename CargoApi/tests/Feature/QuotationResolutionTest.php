<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\QuotationResolution;
use App\Domain\Shared\Enums\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

function quotationResolutionPayload(?string $requestKey = null): array
{
    return [
        'request_key' => $requestKey ?? (string) Str::uuid(),
        'estimate' => [
            'mode' => 'air', 'service' => 'General cargo', 'route' => 'Manila → Cebu',
            'customer' => '', 'shipment' => '5 kg chargeable weight',
            'rateSource' => 'Road2Go 2026 · Air Freight · 001 · p. 1',
            'vatSource' => 'Road2Go 2026 · Air Freight · 001 · p. 2',
            'lines' => [['label' => 'Base freight', 'amount' => 1200,
                'source' => 'Road2Go 2026 · Air Freight · 001 · p. 1', 'basis' => 'Published minimum']],
            'subtotal' => 1200, 'vat' => 144, 'total' => 1344, 'notes' => [],
            'details' => [
                'cargo' => 'Two boxes of dry goods', 'pickupAddress' => 'Manila warehouse',
                'deliveryAddress' => 'Cebu warehouse', 'contact' => '', 'validUntil' => '2026-12-30',
                'resolution' => 'Proceed once the pickup schedule is confirmed.',
            ],
        ],
    ];
}

it('issues a company-scoped daily Manila series and returns the same number on retry', function (): void {
    $this->travelTo(Carbon::parse('2026-12-16 17:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $path = '/api/v1/pricing/quotation-resolutions';
    $payload = quotationResolutionPayload();
    $this->postJson($path, $payload)->assertCreated()
        ->assertJsonPath('data.number', '12172026- Series 0.00001')
        ->assertJsonPath('data.estimate.details.resolution', $payload['estimate']['details']['resolution']);
    $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.number', '12172026- Series 0.00001');
    $this->postJson($path, quotationResolutionPayload())->assertCreated()->assertJsonPath('data.number', '12172026- Series 0.00002');
    $this->travelTo(Carbon::parse('2026-12-17 16:00:00', 'UTC'));
    $this->postJson($path, quotationResolutionPayload())->assertCreated()->assertJsonPath('data.number', '12182026- Series 0.00001');
    expect(QuotationResolution::query()->count())->toBe(3);
    $this->getJson($path)->assertOk()->assertJsonCount(3, 'data.rows')
        ->assertJsonPath('data.rows.0.number', '12182026- Series 0.00001');

    $other = $this->makeCompany('Second freight company');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($otherAdmin)->getJson($path)->assertOk()->assertJsonCount(0, 'data.rows');
    $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.number', '12182026- Series 0.00001');
});

it('requires shipment details and a balanced quote before a manager can record a resolution', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $path = '/api/v1/pricing/quotation-resolutions';
    $payload = quotationResolutionPayload();
    $payload['estimate']['details']['cargo'] = '';
    $this->postJson($path, $payload)->assertUnprocessable()->assertJsonValidationErrors('estimate.details.cargo');
    $payload = quotationResolutionPayload();
    $payload['estimate']['total'] = 1343;
    $this->postJson($path, $payload)->assertUnprocessable()->assertJsonValidationErrors('estimate');
    expect(QuotationResolution::query()->count())->toBe(0);

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($path)->assertForbidden();
    $this->postJson($path, quotationResolutionPayload())->assertForbidden();
});
