<?php

declare(strict_types=1);

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Services\BillingCutoffReminders;
use App\Domain\Billing\Services\BillingSheet;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Customer\Models\Customer;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Support\Money;
use App\Domain\Trip\Models\DeliveryStore;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Dompdf\Canvas;
use Dompdf\Frame;
use Illuminate\Support\Carbon;
use Tests\TestCase;

beforeEach(function (): void {
    /** @var TestCase&object{admin: User, marco: User, driver: Driver, vehicle: Vehicle, customer: Customer, haul: Closure, document: Closure} $this */
    zoneCard();

    $this->seed(NavigationSeeder::class);
    $this->seed(FleetSeeder::class);

    $this->company->update([
        'tin' => '008-123-456-000',
        'address' => 'Iponan, Cagayan de Oro City',
        'contact_name' => 'Elena Bautista',
        'contact_phone' => '0917 555 0100',
        'contact_email' => 'accounts@cargorush.ph',
    ]);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();
    $this->driver = Driver::where('name', 'Marco Reyes')->firstOrFail();
    $this->vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();

    $this->customer = Customer::where('name', 'Negros Fresh Mart')->firstOrFail();
    $this->customer->update([
        'tin' => '004-987-654-000',
        'address' => 'Bacolod City, Negros Occidental',
        'contact' => '0918 222 3344',
    ]);

    $this->haul = function (array $overrides = []): string {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            'origin' => 'Bacolod',
            'destination' => 'Iloilo',
            'cargo' => 'Chilled produce, 8 crates',
            'weight_kg' => 1800,
            'customer_id' => $this->customer->id,
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'scheduled_at' => now()->toIso8601String(),
            'status' => StatusValue::Assigned->value,
            ...$overrides,
        ])->json('data.id');

        $this->passPreTripCheck($id);
        $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();
        $this->actingAs($this->marco)
            ->deliverFleetTrip(['receiver_name' => 'R. Uy'])
            ->assertOk();

        return $id;
    };

    $this->document = function (): array {
        $invoice = Invoice::query()->firstOrFail();

        return $this->actingAs($this->admin)
            ->getJson("/api/v1/billing/{$invoice->id}/document")
            ->assertOk()
            ->json('data');
    };
});

describe('the delivery invoice', function (): void {
    it('uses the freight layout only for the Safeexpress section in a mixed billing sheet', function (): void {
        $this->customer->update(['name' => 'Convenience Distribution Inc. (CDI) - CDO']);
        $safe = Customer::create(['name' => 'Safe Express', 'contact' => 'Dispatch']);
        $ids = [($this->haul)(), ($this->haul)(['customer_id' => $safe->id])];
        $this->actingAs($this->admin);
        [$cdiLog, $safeLog] = array_map(fn ($id) => Trip::findOrFail($id)->deliveryLog, $ids);
        $slip = ['dispatch_slip_number' => '0017-SE'];
        $this->patchJson("/api/v1/delivery-logs/{$safeLog->id}/dispatch-slip", $slip)->assertOk()
            ->assertJsonPath('data.dispatch_slip_number', '0017-SE');
        $this->patchJson("/api/v1/delivery-logs/{$cdiLog->id}/dispatch-slip", $slip)->assertUnprocessable();
        $this->patchJson("/api/v1/delivery-logs/{$cdiLog->id}/drops", ['drop_count' => 5])->assertUnprocessable();
        $this->getJson("/api/v1/delivery-logs/{$cdiLog->id}")->assertJsonMissingPath('data.drop_count');
        $this->patchJson("/api/v1/delivery-logs/{$cdiLog->id}/stripping", [
            'stripping_box_count' => 3, 'stripping_rate_cents' => 250,
        ])->assertUnprocessable();
        $this->getJson("/api/v1/delivery-logs/{$cdiLog->id}")->assertJsonMissingPath('data.stripping_box_count')
            ->assertJsonMissingPath('data.stripping_rate_cents');
        $this->getJson("/api/v1/delivery-logs/{$cdiLog->id}")->assertOk()->assertJsonMissingPath('data.dispatch_slip_number');
        $this->getJson("/api/v1/billing?customer_id={$safe->id}")->assertOk()->assertJsonPath('data.0.dispatch_slip_number', '0017-SE');
        $this->getJson("/api/v1/billing?customer_id={$this->customer->id}")->assertOk()->assertJsonMissingPath('data.0.dispatch_slip_number');
        expect($this->get("/api/v1/billing/export?customer_id={$safe->id}")->assertOk()->streamedContent())->toContain('Dispatch slip number', '0017-SE');
        expect($this->get("/api/v1/billing/export?customer_id={$this->customer->id}")->assertOk()->streamedContent())->not->toContain('Dispatch slip number');
        $safeInvoice = Invoice::where('trip_id', $ids[1])->sole();
        $line = $this->getJson("/api/v1/billing/{$safeInvoice->id}/document")->assertOk()->json('data.lines.0.description');
        expect($line)->toContain('Dispatch slip number: 0017-SE');
        $sheet = app(BillingSheet::class);
        $html = $sheet->html(Invoice::whereIn('trip_id', $ids)->get());
        $dom = new DOMDocument;
        @$dom->loadHTML($html);
        $sections = (new DOMXPath($dom))->query('//section');
        expect($sections->length)->toBe(2);
        foreach ($sections as $section) {
            $text = $section->textContent;
            if (str_contains($text, $safe->name)) {
                expect($text)->toContain('Dispatch slip number', '0017-SE', 'Quoted rate', 'Truck type / capacity', 'Received by')
                    ->toContain('No. of drops', 'Extra drop fee', 'ALBERTO ATAMOSA - OIC')
                    ->not->toContain('Store description', 'Additional Zone', 'Billing Invoice', 'For review');
            } else {
                expect($text)->toContain($this->customer->name, 'Billing Invoice', 'For review', 'Store description', 'Additional Zone', 'No. of drops')
                    ->not->toContain('Dispatch slip number', '0017-SE', 'Quoted rate', 'Received by', 'Extra drop fee', 'ALBERTO ATAMOSA - OIC');
            }
        }
        expect($sheet->document($html)->output())->toStartWith('%PDF-');
    });

    it('centers one date cell across all trips and store continuation rows for that day', function (): void {
        $id = ($this->haul)();
        $sheet = app(BillingSheet::class)->data(Invoice::where('trip_id', $id)->get());
        $section = $sheet['sections']->sole();
        $row = $section['rows']->sole();
        $section['rows'] = collect([
            [...$row, 'date' => '2026-12-16', 'plate' => 'FIRST', 'store_description' => null, 'stores' => range(1, 21)],
            [...$row, 'date' => '2026-12-16', 'plate' => 'SECOND'],
            [...$row, 'date' => '2026-12-17', 'plate' => 'THIRD'],
        ]);
        $sheet['sections'] = collect([$section]);
        $html = view('pdf.billing-sheet', $sheet)->render();
        expect($html)->toContain('class="center trip-date" rowspan="3">2026-12-16</td>',
            'class="center trip-date" rowspan="1">2026-12-17</td>', 'rowspan="2">FIRST</td>');
        expect(app(BillingSheet::class)->document($html)->output())->toStartWith('%PDF-');
    });

    it('keeps store grids in the same column when a busy delivery date spans PDF pages', function (): void {
        $id = ($this->haul)();
        $billing = app(BillingSheet::class);
        $sheet = $billing->data(Invoice::where('trip_id', $id)->get());
        $section = $sheet['sections']->sole();
        $row = $section['rows']->sole();
        $remarks = str_repeat('Check the warehouse gate. ', 12).'Call dispatch.';
        $section['rows'] = collect(range(1, 55))->map(fn ($i) => [
            ...$row, 'date' => $i <= 5 ? '2026-12-22' : '2026-12-23',
            'plate' => "CBR $i", 'destination' => 'COC', 'drops' => 10, 'stores' => range(5756, 5765),
            'remarks' => $i === 1 ? $remarks : null,
        ]);
        $sheet['sections'] = collect([$section]);

        $html = view('pdf.billing-sheet', $sheet)->render();
        expect($html)->toContain('<div class="zone-remarks">'.$remarks.'</div>');
        $pdf = $billing->document($html);
        $positions = [];
        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'begin_frame',
            'f' => static function (Frame $frame, Canvas $canvas) use (&$positions): void {
                $node = $frame->get_node();
                if ($node instanceof DOMElement && $node->getAttribute('class') === 'stores') {
                    $positions[$canvas->get_page_number()][] = round($frame->get_position('x'), 1);
                }
            },
        ]]);
        $pdf->render();

        $columns = array_merge(...array_values($positions));
        expect(count($positions))->toBeGreaterThan(1)
            ->and($columns)->toHaveCount(55)
            ->and(array_unique($columns))->toHaveCount(1);
    });

    it('prints remarks without an additional zone or charge', function (): void {
        $id = ($this->haul)(['notes' => 'Use Gate 3']);
        $sheet = app(BillingSheet::class);
        $invoices = Invoice::where('trip_id', $id)->get();
        $row = $sheet->data($invoices)['sections']->sole()['rows']->sole();
        expect($row['additional_zone'])->toBeNull()
            ->and($row['rate_cents'])->toBe($invoices->sole()->trip->price_cents)
            ->and($sheet->html($invoices))->toContain('<tr class="day-start with-remarks">', '<div class="zone-remarks">Use Gate 3</div>');
    });

    it('prints additional zone remarks after stores without replacing the destination or capacity', function (): void {
        $id = ($this->haul)();
        $trip = Trip::findOrFail($id);
        $zone = $trip->pricingZone->replicate();
        $zone->fill(['name' => 'Extra', 'code' => 'E2'])->save();
        $rate = $this->customer->rates()->create(['label' => 'Customer band', 'amount_cents' => $trip->price_cents]);
        $rate->forceFill(['zone_rate' => ['band' => ['code' => 'L']]])->save();
        $trip->forceFill(['customer_rate_id' => $rate->id, 'pricing_zone_id' => null])->save();
        $trip->update([
            'delivery_stops' => array_map(fn ($number) => ['store_number' => (string) $number], range(5537, 5543)),
            'additional_zone_id' => $zone->id, 'notes' => 'Second delivery at North Gate',
        ]);
        $sheet = app(BillingSheet::class);
        $html = $sheet->html(Invoice::where('trip_id', $id)->get());
        expect($html)->toContain('Additional Zone', '>L</td>', '>E2</td>', 'Iloilo', '5537', '5543', 'CBM</td>', 'colspan="13">Second delivery at North Gate')
            ->and(substr_count($html, 'Second delivery at North Gate'))->toBe(1);
        $pdf = $sheet->document($html)->output();
        expect($pdf)->toStartWith('%PDF-');
    });

    it('prints the trip truck capacity in Remarks with a vehicle and standard fallback', function (): void {
        $size17 = TruckSize::query()->where('cbm', 17)->firstOrFail();
        $size54 = TruckSize::query()->where('cbm', 54)->firstOrFail();
        $this->vehicle->update(['truck_size_id' => $size54->id]);
        $id = ($this->haul)(['truck_size_id' => $size17->id]);
        $sheet = app(BillingSheet::class);
        $invoices = fn () => Invoice::query()->where('trip_id', $id)->get();

        expect($sheet->html($invoices()))->toContain('>17 CBM</td>');
        Trip::findOrFail($id)->update(['truck_size_id' => null]);
        expect($sheet->html($invoices()))->toContain('>54 CBM</td>');
        $this->vehicle->update(['truck_size_id' => null]);
        expect($sheet->html($invoices()))->toContain('>28 CBM</td>');
    });

    it('downloads a billing sheet with the destination and store description for each trip type', function (string $type, string $description): void {
        $this->company->update(['code' => 'cargorush-trucking-services']);

        $store = DeliveryStore::create(['name' => 'North Store', 'address' => 'North Road', 'store_number' => '0042']);
        $secondStore = DeliveryStore::create(['name' => 'South Store', 'address' => 'South Road', 'store_number' => '0099']);
        $selected = ($this->haul)(['trip_type' => $type, 'destination' => 'Iloilo']);
        $tripUrl = "/api/v1/trips/{$selected}";
        $this->actingAs($this->admin)->patchJson($tripUrl, ['store_description' => str_repeat('a', 256)])->assertJsonValidationErrors('store_description');
        if ($type === 'stock_transfer') {
            $this->patchJson($tripUrl, ['store_description' => 'Old route description'])->assertOk()
                ->assertJsonPath('data.store_description', 'OLD ROUTE DESCRIPTION')->assertJsonPath('data.destination', 'ILOILO');
            $this->patchJson($tripUrl, ['warehouse_name' => 'North Warehouse'])->assertJsonValidationErrors('warehouse_name');
        } else {
            $this->patchJson($tripUrl, ['store_description' => 'Custom text'])->assertJsonValidationErrors('store_description');
            $this->patchJson($tripUrl, ['warehouse_name' => 'North Warehouse'])->assertOk()
                ->assertJsonPath('data.warehouse_name', 'NORTH WAREHOUSE')->assertJsonPath('data.destination', 'ILOILO');
        }
        Trip::findOrFail($selected)->update(['delivery_stops' => [[
            'store_id' => $store->id, 'name' => $store->name, 'address' => $store->address,
        ]]]);
        $other = ($this->haul)(['store_ids' => [$store->id, $secondStore->id]]);
        $invoices = Invoice::query()->whereIn('trip_id', [$selected, $other])->get();
        $invoice = $invoices->firstWhere('trip_id', $selected);
        $invoice->updateQuietly([
            'net_amount_cents' => 300_000, 'vat_cents' => 36_000,
            'amount_cents' => 336_000, 'withholding_cents' => 0,
        ]);
        $payload = ['invoice_ids' => [$invoice->id], 'action' => 'billed', 'download_sheet' => true];
        $this->actingAs($this->admin)->postJson('/api/v1/billing/trip-status', $payload)->assertUnprocessable();
        expect($invoice->refresh()->tripBillingStatus())->toBe('pending');
        $payload['billing_numbers'] = [$invoice->id => '00042'];

        $this->actingAs($this->marco)->postJson('/api/v1/billing/trip-status', $payload)->assertForbidden();
        if ($type === 'stock_transfer') {
            Trip::findOrFail($selected)->update(['pricing_zone_id' => Trip::findOrFail($other)->pricing_zone_id]);
        }
        $response = $this->actingAs($this->admin)->postJson('/api/v1/billing/trip-status', $payload)
            ->assertOk()->assertDownload('billing-invoice-00042.pdf')->assertHeader('Content-Type', 'application/pdf');

        $sheet = app(BillingSheet::class)->data(Invoice::query()->whereKey($invoice->id)->get());
        $section = $sheet['sections']->sole();
        $destination = $type === 'stock_transfer' ? 'STOCK TRANSFER' : 'ILOILO - NORTH WAREHOUSE';
        expect($response->getContent())->toStartWith('%PDF-')
            ->and($invoice->refresh()->tripBillingStatus())->toBe('billed')
            ->and($invoices->firstWhere('trip_id', $other)->refresh()->tripBillingStatus())->toBe('pending')
            ->and($section['rows']->sole()['stores'])->toBe([])
            ->and($section['rows']->sole()['store_description'])->toBe($description)
            ->and($section['rows']->sole()['destination'])->toBe($destination)
            ->and($section['deduction_cents'])->toBe(6_000)
            ->and($section['due_cents'])->toBe(330_000)
            ->and($invoice->withholding_cents)->toBe(0);
        expect(view('pdf.billing-sheet', $sheet)->render())
            ->toContain('>'.$destination.'</td>', '<td class="store-type">'.$description.'</td>')
            ->toContain('CargoRush Trucking Services', '<h1>Billing Invoice - RDC CDO</h1>', '<strong>TIN</strong> 008-123-456-000')
            ->toContain('<strong>Customer name</strong> Negros Fresh Mart', '<strong>TIN</strong> 004-987-654-000')
            ->toContain('<strong>Date</strong> '.Carbon::parse($section['rows']->sole()['billed_date'])->format('F j, Y'))
            ->toContain('<strong>Invoice number</strong> '.$invoice->billing_number, '<strong>Covered dates</strong>')
            ->not->toContain('<td>0042</td>', '<strong>Currency</strong>');
        $normal = app(BillingSheet::class)->data(Invoice::query()->where('trip_id', $other)->get());
        expect($normal['sections']->sole()['rows']->sole()['stores'])->toBe(['0042', '0099']);
        if ($type === 'stock_transfer') {
            expect($section['rows']->sole()['zone'])->toBeNull();
            $this->patchJson($tripUrl, ['origin' => null])->assertOk();
            $destinationOnly = app(BillingSheet::class)->data(Invoice::query()->whereKey($invoice->id)->get());
            expect($destinationOnly['sections']->sole()['rows']->sole()['store_description'])->toBe('ILOILO');

            $this->patchJson($tripUrl, ['origin' => 'Pagadian', 'destination' => 'Opol'])->assertOk();
            $updated = app(BillingSheet::class)->data(Invoice::query()->whereKey($invoice->id)->get());
            expect(view('pdf.billing-sheet', $updated)->render())->toContain('<td class="store-type">PAGADIAN TO OPOL</td>');
        } else {
            $this->patchJson($tripUrl, ['destination' => null])->assertOk();
            $warehouseOnly = app(BillingSheet::class)->data(Invoice::query()->whereKey($invoice->id)->get());
            expect($warehouseOnly['sections']->sole()['rows']->sole()['destination'])->toBe('NORTH WAREHOUSE');

            $this->patchJson($tripUrl, ['destination' => 'Iloilo'])->assertOk();
            $this->patchJson($tripUrl, ['warehouse_name' => null])->assertOk()->assertJsonPath('data.warehouse_name', null);
            $cleared = app(BillingSheet::class)->data(Invoice::query()->whereKey($invoice->id)->get());
            expect(view('pdf.billing-sheet', $cleared)->render())->toContain('>ILOILO</td>', '<td class="store-type">SPECIAL TRIP</td>')
                ->not->toContain('NORTH WAREHOUSE');
        }
    })->with([
        ['stock_transfer', 'BACOLOD TO ILOILO'],
        ['special', 'SPECIAL TRIP'],
    ]);

    it('validates stripping and freezes the SafeExpress box count and rate only when billed', function (): void {
        $this->customer->update(['name' => 'Safe Express']);
        $id = ($this->haul)(['price_cents' => 100000]);
        $log = Trip::findOrFail($id)->deliveryLog;
        $invoice = Invoice::where('trip_id', $id)->sole();
        $url = "/api/v1/delivery-logs/{$log->id}/stripping";
        $input = ['stripping_box_count' => 12, 'stripping_rate_cents' => 1250];
        $clear = ['stripping_box_count' => null, 'stripping_rate_cents' => null];
        $this->actingAs($this->marco)->patchJson($url, $input)->assertForbidden();
        $this->actingAs($this->admin);
        $log->update(['status' => StatusValue::InTransit]);
        $this->patchJson($url, $input)->assertUnprocessable();
        $log->update(['status' => StatusValue::Delivered]);
        foreach (['stripping_box_count' => 65536, 'stripping_rate_cents' => 100000001] as $field => $over) {
            foreach ([0, -1, 1.5, null, $over] as $invalid) {
                $this->patchJson($url, [...$input, $field => $invalid])->assertJsonValidationErrors($field);
            }
        }

        $this->patchJson($url, $input)->assertOk()->assertJsonFragment($input);
        $this->getJson("/api/v1/delivery-logs/{$log->id}")->assertOk()->assertJsonFragment($input);
        $billing = "/api/v1/billing?customer_id={$this->customer->id}";
        $this->getJson($billing)->assertOk()->assertJsonPath('data.0.stripping_fee_cents', 15000)
            ->assertJsonPath('data.0.net_amount_cents', 115000);
        $sheet = app(BillingSheet::class);
        $preview = $sheet->data(Invoice::whereKey($invoice->id)->get())['sections']->sole();
        expect($preview)->toMatchArray([
            'stripping_boxes' => 12, 'stripping_cents' => 15000, 'subtotal_cents' => 115000,
            'vat_cents' => 13800, 'due_cents' => 126500,
        ])->and($invoice->fresh()->stripping_charge)->toBeNull();
        $this->patchJson($url, $clear)->assertOk()->assertJsonFragment($clear);
        $this->getJson($billing)->assertJsonPath('data.0.net_amount_cents', 100000);
        $this->patchJson($url, $input)->assertOk();
        $bill = ['invoice_ids' => [$invoice->id], 'action' => 'billed'];
        $this->postJson('/api/v1/billing/trip-status', $bill)->assertNoContent();
        $this->patchJson($url, ['stripping_box_count' => 1, 'stripping_rate_cents' => 299])->assertOk();
        $this->postJson('/api/v1/billing/trip-status', $bill)->assertNoContent();
        $this->getJson("/api/v1/billing/{$invoice->id}")->assertOk()->assertJsonFragment($input)
            ->assertJsonPath('data.amount_cents', 128800);
        expect($sheet->html(Invoice::whereKey($invoice->id)->get()))->toContain('Stripping (12 boxes)', '12 boxes × 12.50', '150.00')
            ->and(($this->document)()['lines'][0]['description'])->toContain('Stripping for 12 boxes at PHP 12.50 each (PHP 150.00)')
            ->and($this->get("/api/v1/billing/export?customer_id={$this->customer->id}")->streamedContent())->toContain(',12,12.50,150.00');
        $this->postJson('/api/v1/billing/revert-cutoff', [
            'invoice_ids' => [$invoice->id], 'customer_id' => $this->customer->id, 'cutoff' => $preview['rows']->first()['cutoff']['start'],
        ])->assertNoContent();
        expect($invoice->fresh()->net_amount_cents)->toBe(100000)->and($invoice->fresh()->stripping_charge)->toBeNull();
        $this->getJson($billing)->assertJsonPath('data.0.net_amount_cents', 100299);
    });

    it('includes three drops per Safeexpress trip and freezes the excess charge until billing is reverted', function (): void {
        $this->customer->update(['name' => 'Safe Express', 'address' => 'SAFEXPRESS, INC - CAGAYAN DE ORO CITY, SYSU ACCOUNT OPERATION']);
        $this->customer->forceFill(['demurrage_hourly_cents' => 35000])->save();
        $first = ($this->haul)(['price_cents' => 100000]);
        $second = ($this->haul)(['price_cents' => 200000]);
        $log = Trip::findOrFail($second)->deliveryLog;
        $log->update(['dispatch_slip_number' => '10146067', 'demurrage_minutes' => 60]);
        $this->actingAs($this->admin);
        $url = "/api/v1/delivery-logs/{$log->id}/drops";
        foreach ([-1, 1.5, 65536] as $invalid) {
            $this->patchJson($url, ['drop_count' => $invalid])->assertJsonValidationErrors('drop_count');
        }
        $this->patchJson($url, ['drop_count' => 5])->assertOk()->assertJsonPath('data.drop_count', 5);
        Trip::findOrFail($first)->deliveryLog()->update(['drop_count' => 3]);
        $invoices = Invoice::whereIn('trip_id', [$first, $second])->get();
        $invoice = $invoices->firstWhere('trip_id', $second);
        $list = $this->getJson("/api/v1/billing?customer_id={$this->customer->id}")->assertOk()->json('data');
        expect(collect($list)->firstWhere('trip_id', $first)['drop_fee_cents'])->toBe(0)
            ->and(collect($list)->firstWhere('trip_id', $second))->toMatchArray([
                'drop_count' => 5, 'drop_fee_cents' => 70000, 'net_amount_cents' => 305000,
            ]);
        $sheet = app(BillingSheet::class);
        $preview = $sheet->data($invoices)['sections']->sole();
        expect($preview)->toMatchArray([
            'extra_drops' => 2, 'drop_cents' => 70000, 'demurrage_cents' => 35000,
            'subtotal_cents' => 405000, 'vat_cents' => 48600, 'due_cents' => 445500,
        ])->and($invoice->fresh()->drop_charge)->toBeNull();
        $payload = ['invoice_ids' => $invoices->modelKeys(), 'action' => 'billed'];
        $this->postJson('/api/v1/billing/trip-status', $payload)->assertNoContent();
        $this->patchJson($url, ['drop_count' => 4])->assertOk();
        $this->postJson('/api/v1/billing/trip-status', $payload)->assertNoContent();
        $billed = $invoices->fresh();
        expect($billed->sum('amount_cents'))->toBe(453600)
            ->and($invoice->fresh()->drop_charge['count'])->toBe(5)
            ->and($sheet->html($billed))->toContain('Extra drops (2)', '700.00', '3,000.00', '4,455.00')
            ->not->toContain('2 × 350.00');
        $document = $this->getJson("/api/v1/billing/{$invoice->id}/document")->assertOk()->json('data');
        expect($document['lines'][0]['description'])->toContain('Number of drops: 5 (2 extra, PHP 700.00)');
        $this->getJson("/api/v1/billing/{$invoice->id}")->assertOk()->assertJsonPath('data.drop_count', 5);
        expect($this->get("/api/v1/billing/export?customer_id={$this->customer->id}")->streamedContent())->toContain('10146067,5,700.00');
        $this->postJson('/api/v1/billing/revert-cutoff', [
            'invoice_ids' => $invoices->modelKeys(), 'customer_id' => $this->customer->id, 'cutoff' => $preview['rows']->first()['cutoff']['start'],
        ])->assertNoContent();
        expect($invoices->fresh()->sum('net_amount_cents'))->toBe(300000)
            ->and($sheet->data($invoices->fresh())['sections']->sole()['drop_cents'])->toBe(35000);
        $this->patchJson($url, ['drop_count' => null])->assertOk()->assertJsonPath('data.drop_count', null);
        expect($sheet->data($invoices->fresh())['sections']->sole()['drop_cents'])->toBe(0);
    });

    it('totals Safeexpress demurrage by trip and preserves the billed hours and rate on reprint', function (): void {
        $this->customer->update(['name' => 'Safe Express']);
        $first = ($this->haul)(['price_cents' => 10000]);
        $second = ($this->haul)(['price_cents' => 20000]);
        Trip::findOrFail($first)->deliveryLog()->update(['demurrage_minutes' => 90]);
        Trip::findOrFail($second)->deliveryLog()->update(['demurrage_minutes' => 15]);
        $invoices = Invoice::whereIn('trip_id', [$first, $second])->get();
        $payload = ['invoice_ids' => $invoices->modelKeys(), 'action' => 'billed'];
        $this->actingAs($this->admin)->postJson('/api/v1/billing/trip-status', $payload)->assertUnprocessable();
        $this->customer->forceFill(['demurrage_hourly_cents' => 12550])->save();
        $sheet = app(BillingSheet::class);
        $preview = $sheet->data($invoices)['sections']->sole();
        expect($preview['demurrage_minutes'])->toBe(105)
            ->and($preview['demurrage_cents'])->toBe(21963)
            ->and($preview['subtotal_cents'])->toBe(51963)
            ->and($preview['due_cents'])->toBe(57160)
            ->and($invoices->fresh()->sum('net_amount_cents'))->toBe(30000);
        $this->postJson('/api/v1/billing/trip-status', $payload)->assertNoContent();
        $this->customer->forceFill(['demurrage_hourly_cents' => 50000])->save();
        Trip::findOrFail($first)->deliveryLog()->update(['demurrage_minutes' => 0]);
        $this->postJson('/api/v1/billing/trip-status', $payload)->assertNoContent();
        $billed = $invoices->fresh();
        expect($billed->sum('amount_cents'))->toBe(58199)
            ->and($sheet->html($billed))->toContain('Demurrage (1.75 hours)', '125.50', '219.63', '571.60');

        $cutoff = $preview['rows']->first()['cutoff'];
        $this->postJson('/api/v1/billing/revert-cutoff', [
            'invoice_ids' => $invoices->modelKeys(), 'customer_id' => $this->customer->id, 'cutoff' => $cutoff['start'],
        ])->assertNoContent();
        expect($invoices->fresh()->sum('net_amount_cents'))->toBe(30000);
        $this->postJson('/api/v1/billing/trip-status', $payload)->assertNoContent();
        expect($invoices->fresh()->sum('net_amount_cents'))->toBe(42500);
    });

    it('charges VAT on the grouped invoice subtotal and keeps pending trip charges at the quoted rate', function (): void {
        $first = ($this->haul)(['price_cents' => 1004]);
        $second = ($this->haul)(['price_cents' => 1004]);
        $this->customer->update(['vat_treatment' => 'exempt']);
        $exempt = ($this->haul)(['price_cents' => 1004]);
        $this->customer->update(['vat_treatment' => 'vatable']);

        $invoices = Invoice::query()->whereIn('trip_id', [$first, $second, $exempt])->orderBy('id')->get();
        expect($invoices->sum('amount_cents'))->toBe(3012)
            ->and($invoices->sum('vat_cents'))->toBe(0);

        $preview = app(BillingSheet::class)->data($invoices)['sections']->sole();
        expect($preview['rows']->first()['pending'])->toBeTrue()
            ->and($preview['subtotal_cents'])->toBe(3012)
            ->and($preview['vat_cents'])->toBe(241)
            ->and($preview['total_cents'])->toBe(3253)
            ->and($preview['deduction_cents'])->toBe(60)
            ->and($preview['due_cents'])->toBe(3193)
            ->and($invoices->fresh()->sum('vat_cents'))->toBe(0);

        $this->actingAs($this->admin)->postJson('/api/v1/billing/trip-status', [
            'invoice_ids' => $invoices->modelKeys(), 'action' => 'billed',
        ])->assertNoContent();

        $billed = $invoices->fresh();
        expect($billed->pluck('billing_number')->unique())->toHaveCount(1)
            ->and($billed->firstWhere('trip_id', $exempt)->vat_cents)->toBe(0)
            ->and($billed->sum('vat_cents'))->toBe(241)
            ->and($billed->sum('amount_cents'))->toBe(3253);

        $sheet = app(BillingSheet::class)->data($billed)['sections']->sole();
        expect($sheet['subtotal_cents'])->toBe(3012)
            ->and($sheet['vat_cents'])->toBe(241)
            ->and($sheet['total_cents'])->toBe(3253);

        $this->artisan('cargo:invoices-requote')->assertSuccessful();
        expect($billed->fresh()->sum('vat_cents'))->toBe(241);
    });

    it('marks selected trip invoices billed and settles them in full only after billing', function (?int $dateOffset): void {
        $first = ($this->haul)();
        $second = ($this->haul)();
        $invoices = Invoice::query()->whereIn('trip_id', [$first, $second])->orderBy('id')->get();
        $ids = $invoices->modelKeys();
        $endpoint = '/api/v1/billing/trip-status';
        $payment = [
            'invoice_ids' => $ids,
            'action' => 'paid',
            'method' => 'cash',
            'reference' => 'RECEIPT-42',
        ];
        $expectedDate = now('Asia/Manila')->addDays($dateOffset ?? 0)->toDateString();
        if ($dateOffset !== null) {
            $payment['paid_on'] = $expectedDate;
        }

        $this->actingAs($this->marco)->postJson($endpoint, $payment)->assertForbidden();
        $this->actingAs($this->admin)->postJson($endpoint, $payment)->assertUnprocessable();
        $this->postJson($endpoint, [
            'invoice_ids' => [$ids[0]],
            'action' => 'billed',
        ])->assertNoContent();

        $this->getJson("/api/v1/billing/{$ids[0]}/document")
            ->assertOk()
            ->assertJsonPath('data.billing_status', 'billed');
        $this->getJson("/api/v1/billing/{$ids[1]}")
            ->assertOk()
            ->assertJsonPath('data.billing_status', 'pending');

        $this->postJson($endpoint, $payment)->assertUnprocessable();
        expect(Payment::query()->count())->toBe(0);

        $this->postJson($endpoint, ['invoice_ids' => $ids, 'action' => 'billed'])->assertNoContent();
        $this->postJson($endpoint, $payment)->assertNoContent();
        $this->postJson($endpoint, $payment)->assertNoContent();
        expect(Payment::query()->count())->toBe(2);

        foreach ($invoices->fresh() as $invoice) {
            $this->getJson("/api/v1/billing/{$invoice->id}")
                ->assertOk()
                ->assertJsonPath('data.billing_status', 'paid')
                ->assertJsonPath('data.balance_cents', 0);

            $record = $invoice->payments()->sole();
            expect($record->amount_cents)->toBe($invoice->dueCents())
                ->and($record->method)->toBe('cash')
                ->and($record->reference)->toBe('RECEIPT-42')
                ->and($record->paid_on->toDateString())->toBe($expectedDate);
        }
    })->with([
        'date omitted' => [null],
        'past date' => [-7],
        'future date' => [14],
    ]);

    it('splits CDI CDO at midnight in Manila and continues the regular calendar after January 5', function (): void {
        $this->customer->update(['name' => 'Convenience Distribution Inc. (CDI) - CDO']);
        $id = $this->customer->id;
        $this->travelTo(Carbon::parse('2026-12-31 15:59:59 UTC'));
        $december = ($this->haul)();
        $this->travelTo(Carbon::parse('2026-12-31 16:00:00 UTC'));
        $january = ($this->haul)();
        $this->actingAs($this->admin);
        $invoices = Invoice::query()->whereIn('trip_id', [$december, $january])->get()->keyBy('trip_id');
        $dec = BillingCutoff::forAccount('2026-12-26', $id);
        $jan = BillingCutoff::forAccount('2027-01-05', $id);
        expect(array_values($dec))->toBe(['2026-12-26', '2026-12-31', '2027-01-02', '2027-01-03', '2027-01-19'])
            ->and(array_values($jan))->toBe(['2027-01-01', '2027-01-05', '2027-01-07', '2027-01-08', '2027-01-19'])
            ->and(BillingCutoff::forInvoice($invoices[$december]))->toBe($dec)
            ->and(BillingCutoff::forInvoice($invoices[$january]))->toBe($jan)
            ->and(BillingCutoff::forTrip($invoices[$january]->trip))->toBe($jan)
            ->and(BillingCutoff::forAccount('2027-01-06', $id))->toMatchArray(['start' => '2027-01-06', 'end' => '2027-01-15'])
            ->and(BillingCutoff::forAccount('2027-12-31', $id))->toMatchArray(['start' => '2027-12-26', 'end' => '2028-01-05'])
            ->and(app(BillingSheet::class)->data($invoices)['sections'])->toHaveCount(2);

        $reminders = app(BillingCutoffReminders::class);
        foreach ([[$dec, $december, $january], [$jan, $january, $december]] as [$period, $included, $excluded]) {
            $start = $period['start'];
            $end = $period['end'];
            $this->get("/api/v1/billing/cutoff.pdf?cutoff={$start}")->assertOk()
                ->assertDownload("billing-cutoff-{$start}-to-{$end}.pdf");
            $csv = $this->get("/api/v1/billing/export?customer_id={$id}&cutoff={$start}")->assertOk()->streamedContent();
            expect($csv)->toContain($invoices[$included]->number)->not->toContain($invoices[$excluded]->number);
            expect(collect($reminders->forDay($period['billing_from']))->sole())
                ->toMatchArray(['start' => $start, 'end' => $end, 'invoice_count' => 1]);
        }

        $this->postJson('/api/v1/billing/trip-status', [
            'invoice_ids' => $invoices->values()->modelKeys(), 'action' => 'billed',
        ])->assertNoContent();
        expect($invoices->fresh()->pluck('billing_number')->unique())->toHaveCount(2);
        expect(collect($reminders->forDay('2027-01-19'))->pluck('start')->sort()->values()->all())
            ->toBe(['2026-12-26', '2027-01-01']);
    });

    it('uses the Manila delivery date for the same cutoff on the list, document, and export', function (
        string $utcDay,
        array $dates,
        bool $weekly = false,
    ): void {
        if ($weekly) {
            $this->customer->update(['name' => 'Safe Express']);
        }
        $this->travelTo(Carbon::parse("{$utcDay} 16:30:00 UTC"));
        ($this->haul)(['scheduled_at' => "{$utcDay}T15:30:00Z"]);

        $invoice = Invoice::query()->firstOrFail();
        $cutoff = array_combine(['start', 'end', 'billing_from', 'billing_to', 'payment_target'], $dates);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/billing')
            ->assertOk()
            ->assertJsonPath('data.0.billing_cutoff', $cutoff);
        expect(($this->document)()['billing_cutoff'])->toBe($cutoff);

        $matching = $this->get('/api/v1/billing/export?cutoff='.$cutoff['start'])->assertOk()->streamedContent();
        $other = $this->get('/api/v1/billing/export?cutoff=none')->assertOk()->streamedContent();
        expect($matching)->toContain($invoice->number, implode(',', $cutoff))
            ->and($other)->not->toContain($invoice->number);
    })->with([
        'Safeexpress Tuesday' => ['2027-01-04', ['2026-12-30', '2027-01-05', '2027-01-07', '2027-01-08', '2027-01-19'], true],
        'Safeexpress Wednesday' => ['2027-01-05', ['2027-01-06', '2027-01-12', '2027-01-14', '2027-01-15', '2027-01-29'], true],
        '6 to 15' => ['2026-12-05', ['2026-12-06', '2026-12-15', '2026-12-17', '2026-12-18', '2026-12-29']],
        '16 to 25' => ['2026-12-15', ['2026-12-16', '2026-12-25', '2026-12-27', '2026-12-28', '2027-01-09']],
        '26 to 5' => ['2026-12-25', ['2026-12-26', '2027-01-05', '2027-01-07', '2027-01-08', '2027-01-19']],
        'early in the following month' => ['2027-01-04', ['2026-12-26', '2027-01-05', '2027-01-07', '2027-01-08', '2027-01-19']],
        'February without a 29th' => ['2027-02-05', ['2027-02-06', '2027-02-15', '2027-02-17', '2027-02-18', '2027-02-28']],
        'February with a 29th' => ['2028-02-05', ['2028-02-06', '2028-02-15', '2028-02-17', '2028-02-18', '2028-02-29']],
    ]);

    it('says who is billing, with their TIN and their mark', function (): void {
        ($this->haul)();

        $issuer = ($this->document)()['issuer'];

        expect($issuer['name'])->toBe($this->company->name)
            ->and($issuer['tin'])->toBe('008-123-456-000')
            ->and($issuer['address'])->toBe('Iponan, Cagayan de Oro City')
            ->and($issuer['contact_phone'])->toBe('0917 555 0100')
            ->and($issuer['contact_email'])->toBe('accounts@cargorush.ph')
            ->and($issuer)->toHaveKey('logo_url');
    });

    it('says who is being billed, with their TIN and VAT treatment', function (): void {
        ($this->haul)();

        $billTo = ($this->document)()['bill_to'];

        expect($billTo['name'])->toBe('Negros Fresh Mart')
            ->and($billTo['tin'])->toBe('004-987-654-000')
            ->and($billTo['address'])->toBe('Bacolod City, Negros Occidental')
            ->and($billTo['contact'])->toBe('0918 222 3344')
            ->and($billTo['vat_treatment'])->not->toBeNull();
    });

    it('calls itself a delivery invoice, and says what was delivered', function (): void {
        ($this->haul)();

        $document = ($this->document)();

        expect($document['document']['title'])->toBe('Delivery Invoice')
            ->and($document['lines'])->toHaveCount(1);

        $line = $document['lines'][0];

        expect($line['origin'])->toBe('Bacolod')
            ->and($line['destination'])->toBe('Iloilo')
            ->and($line['cargo'])->toBe('Chilled produce, 8 crates')
            ->and($line['weight_kg'])->toBe(1800)
            ->and($line['plate'])->toBe('NCR 4412')
            ->and($line['driver'])->toBe('Marco Reyes')
            ->and($line['reference'])->toStartWith('CTS-')
            ->and($line['delivered_at'])->toBe(now()->toDateString());
    });

    it('carries the five figures and the rates that made them', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();
        $totals = ($this->document)()['totals'];

        expect($totals['net_amount_cents'])->toBe($invoice->net_amount_cents)
            ->and($totals['vat_cents'])->toBe($invoice->vat_cents)
            ->and($totals['amount_cents'])->toBe($invoice->net_amount_cents + $invoice->vat_cents)
            ->and($totals['due_cents'])->toBe($invoice->amount_cents - $invoice->withholding_cents)
            ->and($totals['vat_rate_bp'])->toBe($invoice->vat_rate_bp)
            ->and($totals['vat_label'])->not->toBeNull();
    });

    it('writes the amount out in words', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();
        $totals = ($this->document)()['totals'];

        expect($totals['amount_in_words'])
            ->toBe(Money::inWords($invoice->dueCents(), $invoice->currency))
            ->and($totals['amount_in_words'])->toContain('pesos');
    });

    it('works out the credit terms rather than storing them', function (): void {
        ($this->haul)();

        $document = ($this->document)()['document'];
        $invoice = Invoice::query()->firstOrFail();

        expect($document['issued_at'])->toBe($invoice->issued_at->toDateString())
            ->and($document['due_at'])->toBe($invoice->due_at->toDateString())
            ->and($document['terms_days'])->toBe(
                (int) $invoice->issued_at->diffInDays($invoice->due_at),
            );
    });

    it('shows every payment against it, and what is left', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();

        $this->actingAs($this->admin)->postJson('/api/v1/payments', [
            'customer_id' => $this->customer->id,
            'amount_cents' => 100000,
            'paid_on' => now()->subDay()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'BDO-77120',
            'allocations' => [['invoice_id' => $invoice->id, 'amount_cents' => 100000]],
        ])->assertCreated();

        $this->actingAs($this->admin)->postJson('/api/v1/payments', [
            'customer_id' => $this->customer->id,
            'amount_cents' => 50000,
            'paid_on' => now()->toDateString(),
            'method' => 'cash',
            'reference' => 'CR-2201',
            'allocations' => [['invoice_id' => $invoice->id, 'amount_cents' => 50000]],
        ])->assertCreated();

        $document = ($this->document)();

        expect($document['payments'])->toHaveCount(2)
            ->and($document['payments'][0]['reference'])->toBe('BDO-77120')
            ->and($document['payments'][0]['amount_cents'])->toBe(100000)
            ->and($document['payments'][0]['method_label'])->toBe('Bank transfer')
            ->and($document['payments'][1]['reference'])->toBe('CR-2201')
            ->and($document['totals']['paid_cents'])->toBe(150000)
            ->and($document['totals']['balance_cents'])
            ->toBe($invoice->refresh()->dueCents() - 150000);
    });

    it('calls a manual invoice with no haul behind it a sales invoice', function (): void {
        $invoice = $this->actingAs($this->admin)->postJson('/api/v1/billing', [
            'direction' => 'receivable',
            'customer_id' => $this->customer->id,
            'amount_cents' => 500000,
            'issued_at' => now()->toDateString(),
            'due_at' => now()->addDays(30)->toDateString(),
        ])->assertCreated()->json('data');

        $document = $this->actingAs($this->admin)
            ->getJson("/api/v1/billing/{$invoice['id']}/document")
            ->assertOk()
            ->json('data');

        expect($document['document']['title'])->toBe('Sales Invoice')
            ->and($document['lines'])->toHaveCount(1)
            ->and($document['lines'][0]['description'])->toBe('Freight and hauling services')
            ->and($document['lines'][0]['reference'])->toBeNull();
    });

    it('is refused to an account that cannot see billing', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();

        $this->actingAs($this->marco)
            ->getJson("/api/v1/billing/{$invoice->id}/document")
            ->assertForbidden();
    });
});

describe('saving the invoice as a PDF', function (): void {
    it('reprints a selection of receivable and payable documents in one PDF', function (): void {
        $this->actingAs($this->admin);
        $ids = [];
        foreach (['receivable', 'payable'] as $direction) {
            $ids[] = $this->postJson('/api/v1/billing', [
                'direction' => $direction,
                'customer_id' => $this->customer->id,
                'payee' => 'Vendor',
                'amount_cents' => 500000,
                'issued_at' => now()->toDateString(),
                'due_at' => now()->addDays(30)->toDateString(),
            ])->assertCreated()->json('data.id');
        }

        $payload = ['invoice_ids' => $ids, 'format' => 'invoice'];
        $response = $this->postJson('/api/v1/billing/reprint.pdf', $payload)
            ->assertOk()->assertDownload('invoices.pdf');
        expect($response->getContent())->toStartWith('%PDF-');
        $this->actingAs($this->marco)->postJson('/api/v1/billing/reprint.pdf', $payload)->assertForbidden();
    });

    it('downloads the invoice as a PDF named after its number', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();

        $response = $this->actingAs($this->admin)
            ->get("/api/v1/billing/{$invoice->id}/document.pdf")
            ->assertOk();

        expect($response->headers->get('content-type'))->toBe('application/pdf')
            ->and($response->headers->get('content-disposition'))->toContain($invoice->number.'.pdf')
            ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
    });

    it('is refused to an account that cannot see billing', function (): void {
        ($this->haul)();

        $invoice = Invoice::query()->firstOrFail();

        $this->actingAs($this->marco)
            ->get("/api/v1/billing/{$invoice->id}/document.pdf")
            ->assertForbidden();
    });
});

describe('exporting the list', function (): void {
    it('gives back a spreadsheet of the invoices on screen', function (): void {
        ($this->haul)();

        $response = $this->actingAs($this->admin)->get('/api/v1/billing/export')->assertOk();

        expect($response->headers->get('content-type'))->toContain('text/csv');

        $csv = $response->streamedContent();
        $invoice = Invoice::query()->firstOrFail();

        expect($csv)->toContain('Number,Direction,Status,Customer,Trip')
            ->and($csv)->toContain('Withholding')
            ->and($csv)->toContain($invoice->number)
            ->and($csv)->toContain('Negros Fresh Mart')
            ->and($csv)->toContain(number_format($invoice->amount_cents / 100, 2, '.', ''));
    });

    it('honours the filters the list was looking at', function (): void {
        ($this->haul)();

        $csv = $this->actingAs($this->admin)
            ->get('/api/v1/billing/export?direction=payable')
            ->assertOk()
            ->streamedContent();

        expect($csv)->toContain('Number,Direction')
            ->and($csv)->not->toContain('Negros Fresh Mart');
    });
});
