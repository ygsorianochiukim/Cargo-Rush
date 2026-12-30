<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Jobs\SendOwnerDocument;
use App\Domain\Finance\Mail\OwnerDocument;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Printing\Services\PrintableRegistry;
use App\Domain\Printing\Support\Layout;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\DeliveryStore;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\TripTicketService;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->zone = zoneCard();

    $this->seed(NavigationSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(FleetSeeder::class);
    $this->seed(ChartOfAccountsSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->driver = Driver::where('name', 'Marco Reyes')->firstOrFail();
    $this->vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();

    $this->helper = fn (string $name, string $licence) => Driver::create([
        'name' => $name, 'licence_no' => $licence, 'licence_expiry' => '2029-08-31', 'status' => 'available',
    ]);

    $this->trip = fn (array $overrides = []) => $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        'origin' => 'CDI Cagayan',
        'destination' => 'Dologon, Maramag',
        'cargo' => 'Convenience goods, 120 cartons',
        'weight_kg' => 3200,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'scheduled_at' => '2026-09-11T06:00:00+08:00',
        'status' => StatusValue::Assigned->value,
        ...$overrides,
    ])->assertCreated()->json('data');
});

it('books the same vehicle at 22 CBM for chilled trips and 28 CBM for dry trips regardless of customer', function (): void {
    $customer = fn (string $name) => Customer::create(['name' => $name, 'contact' => 'Dispatch']);
    $contis = $customer('Contis');
    $cdi = $customer('CDI');
    $size = fn (int $cbm) => TruckSize::firstOrCreate(['cbm' => $cbm], ['key' => "size-$cbm", 'name' => "$cbm CBM"]);
    $standard = $size(28);
    $chiller = $size(22);
    $dry = TruckCategory::firstOrCreate(['key' => 'dry-goods'], ['name' => 'Dry Goods']);
    $reefer = TruckCategory::firstOrCreate(['key' => 'freezer'], ['name' => 'Freezer / Reefer']);
    $profile = ['truck_category_id' => $reefer->id, 'truck_size_id' => $chiller->id];
    $created = $this->actingAs($this->admin)->postJson('/api/v1/vehicles', [
        'plate' => 'DUAL 123', 'model' => 'Refrigerated van', 'registration_no' => 'DUAL-123', 'capacity_kg' => 8500,
        'truck_size_id' => $standard->id, 'truck_category_id' => $dry->id, 'chiller_profile' => $profile,
    ])->assertCreated()->assertJsonPath('data.truck_size_id', $standard->id)
        ->assertJsonPath('data.chiller_profile.truck_size_id', $chiller->id)->json('data.id');
    $this->patchJson("/api/v1/vehicles/$created", ['truck_category_id' => $reefer->id])
        ->assertUnprocessable()->assertJsonValidationErrors('truck_category_id');
    $this->actingAs($this->admin)->patchJson('/api/v1/vehicles/'.$this->vehicle->id, [
        'truck_size_id' => $standard->id, 'truck_category_id' => $dry->id, 'chiller_profile' => $profile,
    ])->assertOk()->assertJsonPath('data.chiller_profile.truck_category_id', $reefer->id);

    $trip = ($this->trip)(['customer_id' => $contis->id]);
    expect($trip['truck_size_id'])->toBe($standard->id);
    $url = '/api/v1/trips/'.$trip['id'];
    $this->patchJson($url, ['truck_category_id' => $reefer->id])->assertOk()->assertJsonPath('data.truck_size_id', $chiller->id);
    $ticket = app(TripTicketService::class)->build(Trip::findOrFail($trip['id']));
    expect($ticket['vehicle']['size'])->toBe('22 CBM');
    $this->patchJson($url, ['customer_id' => $cdi->id])->assertOk()->assertJsonPath('data.truck_size_id', $chiller->id);
    $this->patchJson($url, ['truck_category_id' => $dry->id])
        ->assertOk()->assertJsonPath('data.truck_size_id', $standard->id);
    $this->patchJson('/api/v1/vehicles/'.$this->vehicle->id, ['chiller_profile' => null])
        ->assertOk()->assertJsonPath('data.chiller_profile', null);
});

it('emails only the linked owner when a trip ticket is printed', function (): void {
    Queue::fake([SendOwnerDocument::class]);
    Mail::fake();
    config(['mail.default' => 'smtp']);

    $owner = Trucker::factory()->approved()->create([
        'trip_ticket_email' => 'tickets@example.com',
        'trip_ticket_cc_email' => 'dispatch@example.com',
        'billing_cc_email' => 'accounting@example.com',
    ]);
    $this->vehicle->update(['owner_trucker_id' => $owner->id]);
    $trip = ($this->trip)(['price_cents' => 300_000, 'allowance_cents' => 0]);
    $ticketUrl = "/api/v1/trips/{$trip['id']}/ticket";

    $this->getJson($ticketUrl)->assertOk();
    $this->get("{$ticketUrl}.pdf")->assertOk();
    Queue::assertNotPushed(SendOwnerDocument::class);

    $print = ['print_id' => (string) Str::uuid()];
    $this->postJson("{$ticketUrl}/print", $print)->assertOk()->assertJsonPath('data.status', 'queued');
    $this->postJson("{$ticketUrl}/print", $print)->assertOk();
    Queue::assertPushed(SendOwnerDocument::class, 1);

    $job = Queue::pushed(SendOwnerDocument::class)->first();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    Mail::assertSent(OwnerDocument::class, function (OwnerDocument $mail) use ($trip): bool {
        return $mail->hasTo('tickets@example.com')
            && $mail->hasCc('dispatch@example.com')
            && ! $mail->hasCc('accounting@example.com')
            && str_contains($mail->render(), "Route: CDI Cagayan → Dologon, Maramag\nPlate number: NCR 4412")
            && str_contains($mail->render(), "Allowance: PHP 0.00\nDiesel price: Not recorded\nTrip rate: PHP 3,000.00")
            && $mail->attachments()[0]->as === 'trip-ticket-'.$trip['reference'].'.pdf'
            && $mail->attachments()[0]->mime === 'application/pdf';
    });
    Mail::assertSentCount(1);

    $this->postJson("{$ticketUrl}/print", ['print_id' => (string) Str::uuid()])->assertOk();
    $owner->update(['trip_ticket_email' => 'changed@example.com']);
    app()->call([Queue::pushed(SendOwnerDocument::class)->last(), 'handle']);
    Mail::assertSentCount(1);
});

it('sends the owner trip ticket through n8n while Laravel mail is set to log', function (string $confirmation): void {
    $this->fundCashFlow(cashOnHand: 50_000);
    Queue::fake([SendOwnerDocument::class]);
    $url = 'https://workflow.example.test/webhook/cargomail';
    config([
        'mail.default' => 'log',
        'services.owner_email.transport' => 'n8n',
        'services.invoice_email.webhook_url' => $url,
        'services.invoice_email.webhook_token' => 'test-token',
    ]);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response(['status' => $confirmation])]);

    $owner = Trucker::factory()->approved()->create([
        'trip_ticket_email' => 'tickets@example.com',
        'trip_ticket_cc_email' => $confirmation === 'sent' ? 'dispatch@example.com' : null,
    ]);
    $this->vehicle->update(['owner_trucker_id' => $owner->id]);
    $this->zone->update(['code' => 'D', 'diesel_baseline_cents' => 8_000]);
    $this->zone->brackets()->update([
        'base_cents' => 1_053_800, 'per_km_cents' => 0, 'per_kg_cents' => 0, 'diesel_step_cents' => 16_000,
    ]);
    $diesel = DieselPrice::create(['effective_on' => '2026-09-01', 'price_per_litre_cents' => 8_600]);
    $helper = ($this->helper)('Jose Santos', 'H01-00-000003');
    $trip = ($this->trip)([
        'destination' => 'Gingoog',
        'pricing_zone_id' => $this->zone->id,
        'helper_ids' => [$helper->id],
        'driver_salary_cents' => 80_000,
        'helper_salary_cents' => 70_000,
        'allowance_cents' => 50_000,
    ]);
    Trip::findOrFail($trip['id'])->forceFill(['dispatch_remarks' => 'Gingoog gihapon sila unya maam/sir'])->saveOrFail();
    $diesel->update(['price_per_litre_cents' => 9_000]);
    $this->postJson("/api/v1/trips/{$trip['id']}/ticket/print", ['print_id' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.status', 'queued');

    $job = Queue::pushed(SendOwnerDocument::class)->sole();
    if ($confirmation === 'sent') {
        app()->call([$job, 'handle']);
    } else {
        expect(fn () => app()->call([$job, 'handle']))
            ->toThrow(RuntimeException::class, 'The n8n email workflow did not confirm owner document delivery.');
    }

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->hasHeader('Authorization', 'Bearer test-token')
        && $request->hasHeader('Idempotency-Key', $job->deliveryId)
        && $request['event'] === 'owner.trip_ticket.printed'
        && $request['to'] === 'tickets@example.com'
        && ($request['cc'] ?? null) === ($confirmation === 'sent' ? 'dispatch@example.com' : null)
        && str_contains($request['message'], "Route: CDI Cagayan → Gingoog\nPlate number: NCR 4412\nZone: D")
        && str_contains($request['message'], "Driver pay: PHP 800.00\nHelper pay (total): PHP 700.00\nAllowance: PHP 500.00")
        && str_contains($request['message'], "Diesel price: PHP 86.00 / L\nDiesel rate: PHP 11,498.00\nDispatch remarks: Gingoog gihapon sila unya maam/sir")
        && $request['attachment']['filename'] === 'trip-ticket-'.$trip['reference'].'.pdf'
        && str_starts_with(base64_decode($request['attachment']['base64']), '%PDF-'));
    $this->assertDatabaseHas('owner_document_deliveries', [
        'id' => $job->deliveryId,
        'status' => $confirmation === 'sent' ? 'sent' : 'failed',
    ]);
})->with(['sent', 'accepted']);

it('fills the ticket in from the trip, the crew and the truck', function (): void {
    $jeffrey = ($this->helper)('Jeffrey Marba', 'H01-00-000001');
    $john = ($this->helper)('John Paul Trasadas', 'H01-00-000002');
    $size = TruckSize::create(['key' => 'test-size', 'name' => 'Large truck', 'cbm' => 54, 'status' => 'active']);
    $this->vehicle->update(['truck_size_id' => $size->id]);

    $trip = ($this->trip)(['helper_ids' => [$john->id, $jeffrey->id]]);

    $ticket = $this->actingAs($this->admin)->getJson("/api/v1/trips/{$trip['id']}/ticket")
        ->assertOk()
        ->json('data');

    expect($ticket['trip']['reference'])->toBe($trip['reference'])
        ->and($ticket['trip']['dispatch_date'])->toBe('2026-09-11')
        ->and($ticket['trip']['cargo'])->toBe('Convenience goods, 120 cartons')
        ->and($ticket['crew']['driver'])->toBe('Marco Reyes')
        ->and($ticket['crew']['licence_no'])->toBe($this->driver->licence_no)
        ->and($ticket['crew']['helper_1'])->toBe('John Paul Trasadas')
        ->and($ticket['crew']['helper_2'])->toBe('Jeffrey Marba')
        ->and($ticket['vehicle']['plate'])->toBe('NCR 4412')
        ->and($ticket['vehicle']['model'])->toBe($this->vehicle->model)
        ->and($ticket['vehicle']['size'])->toBe('54 CBM')
        ->and($ticket['issuer'])->toHaveKeys(['name', 'address', 'contact_email', 'logo_url']);
});

it('shows the start-off date once the trip is dispatched', function (): void {
    $trip = ($this->trip)();
    $url = "/api/v1/trips/{$trip['id']}/ticket";

    expect($this->actingAs($this->admin)->getJson($url)->json('data.trip.start_off_at'))->toBeNull();

    $this->travelTo('2026-09-11 06:30:00');
    $this->actingAs($this->admin)
        ->postJson("/api/v1/trips/{$trip['id']}/dispatch", ['location' => 'CDI Cagayan · Bay 1'])
        ->assertOk();

    expect($this->actingAs($this->admin)->getJson($url)->json('data.trip.start_off_at'))
        ->toBe(now()->toIso8601String());
    $this->getJson($url)->assertJsonPath('data.trip.route_legs.0.at', now()->toIso8601String());
});

it('prints the origin and the first and last stops with their own confirmation fields', function (): void {
    $first = DeliveryStore::create(['name' => 'Bugo Highway', 'store_number' => '4180', 'address' => 'National Highway', 'status' => 'active']);
    $middle = DeliveryStore::create(['name' => 'Middle Stop', 'store_number' => '1234', 'status' => 'active']);
    $last = DeliveryStore::create(['name' => 'Bayabas CDO', 'store_number' => '5944', 'status' => 'active']);
    $printable = app(TripTicketPrintable::class);

    foreach ([[$first->id, $middle->id, $last->id], [$first->id], []] as $storeIds) {
        $trip = ($this->trip)(['store_ids' => $storeIds, 'destination' => 'Bayabas CDO']);
        $proof = DeliveryLog::where('trip_id', $trip['id'])->sole();
        $proof->update(['receiver_name' => 'Store Receiver', 'delivered_at' => '2026-09-11 03:15:00']);

        $ticket = $this->getJson("/api/v1/trips/{$trip['id']}/ticket")->assertOk()->json('data');
        $legs = $ticket['trip']['route_legs'];
        $printed = $printable->data($ticket)['pages'][0]['tables']['legs']['rows'];
        expect($printed[0]['segment'])->toBe('Origin')
            ->and($printed[0]['location'])->toBe('CDI Cagayan')
            ->and($legs[0]['signee'])->toBeNull();
        if ($storeIds === []) {
            expect($legs)->toHaveCount(2)
                ->and($printed[1]['segment'])->toBe('First Drop-off')
                ->and($printed[1]['location'])->toBe('Bayabas CDO')
                ->and($legs[1]['at'])->toBe($proof->delivered_at->toIso8601String())
                ->and($printed[1]['signee'])->toContain('Store Receiver');

            continue;
        }
        expect($legs[1]['segment'])->toBe('First Drop-off')
            ->and($legs[1]['location'])->toBe("Store #4180 - Bugo Highway\nNational Highway")
            ->and($legs[1]['dropoff'])->toBeTrue()
            ->and($printed[1]['signee'])->toContain('________________');

        if (count($storeIds) === 3) {
            expect($legs[1]['at'])->toBeNull()
                ->and($legs)->toHaveCount(3)
                ->and($legs[2]['segment'])->toBe('Last Drop-off')
                ->and($legs[2]['signee'])->toBeNull()
                ->and($printed[2]['location'])->toBe('Store #5944 - Bayabas CDO')
                ->and($printed[2]['time'])->toBe('________________');

            $pdf = $this->get("/api/v1/trips/{$trip['id']}/ticket.pdf")->assertOk()->getContent();
            expect(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBe(1);
        } else {
            expect($legs[1]['at'])->toBe($proof->delivered_at->toIso8601String())
                ->and($printed[1]['signee'])->toContain('Store Receiver');
        }
    }
});

it('upgrades a saved trip ticket layout while keeping customised headers', function (): void {
    $printable = app(TripTicketPrintable::class);
    $registry = app(PrintableRegistry::class);
    $legacy = $printable->defaults();
    $legacy['elements'] = collect($legacy['elements'])
        ->reject(fn (array $element): bool => str_starts_with($element['id'], 'allowance_')
            || in_array($element['id'], ['particulars', 'manifest_l3', 'manifest_v3', 'manifest_rule3'], true))
        ->map(fn (array $element): array => $element['id'] === 'title' ? [...$element, 'text' => 'Custom trip title'] : $element)
        ->push(Layout::text('cert_heading', 'Certification', 'bottom', 0, 0, 90, 'Certification'))
        ->values()->all();
    $registry->save($printable, $legacy);

    $elements = collect($registry->layout($printable)['elements'])->keyBy('id');
    expect($elements->has('cert_heading'))->toBeFalse()
        ->and($elements->has('manifest_v3', 'particulars', 'allowance_role0'))->toBeTrue()
        ->and($elements['title']['text'])->toBe('Custom trip title');
});

it('carries the dispatch checklist the paper form has', function (): void {
    $trip = ($this->trip)();

    $checklist = $this->actingAs($this->admin)->getJson("/api/v1/trips/{$trip['id']}/ticket")->json('data.checklist');

    expect(array_column($checklist, 'section'))->toBe(array_keys(TripTicketService::CHECKLIST))
        ->and($checklist[0]['items'][0])->toBe([
            'key' => 'licence',
            'label' => "Valid driver's license with appropriate classification",
            'answer' => null,
        ]);
});

it('leaves the helper boxes empty on a run with no helpers', function (): void {
    $trip = ($this->trip)();

    $crew = $this->actingAs($this->admin)->getJson("/api/v1/trips/{$trip['id']}/ticket")->json('data.crew');

    expect($crew['helper_1'])->toBeNull()->and($crew['helper_2'])->toBeNull()->and($crew['more_helpers'])->toBe([]);
});

it('needs trips.view', function (): void {
    $trip = ($this->trip)();

    $trucker = User::create([
        'name' => 'Partner', 'email' => 'partner@test.test',
        'password' => 'password', 'role' => Role::Trucker->value,
    ]);

    $this->actingAs($trucker)->getJson("/api/v1/trips/{$trip['id']}/ticket")->assertForbidden();
    $this->actingAs($trucker)->get("/api/v1/trips/{$trip['id']}/ticket.pdf")->assertForbidden();
});

it('downloads a one-page trip ticket as a PDF named after the trip', function (): void {
    $trip = ($this->trip)();

    $response = $this->actingAs($this->admin)->get("/api/v1/trips/{$trip['id']}/ticket.pdf")->assertOk();
    $pdf = (string) $response->getContent();

    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain("trip-ticket-{$trip['reference']}.pdf")
        ->and(substr($pdf, 0, 5))->toBe('%PDF-')
        ->and(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBe(1);
});

describe('the dispatch checklist, answered on the phone', function (): void {
    beforeEach(function (): void {
        $this->marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();

        $this->sheet = fn (string $answer = 'yes', array $overrides = []) => [
            ...array_fill_keys(TripTicketService::keys(), $answer),
            ...$overrides,
        ];
    });

    it('gives the phone the lines to ask', function (): void {
        $sections = $this->actingAs($this->marco)->getJson('/api/v1/trips/dispatch-checklist')
            ->assertOk()
            ->json('data');

        expect($sections)->toHaveCount(4)
            ->and($sections[0]['items'][0])->toBe([
                'key' => 'licence',
                'label' => "Valid driver's license with appropriate classification",
            ]);
    });

    it('prints the ticks the driver gave', function (): void {
        $trip = ($this->trip)();

        $this->actingAs($this->marco)
            ->postJson("/api/v1/trips/{$trip['id']}/dispatch-checklist", [
                'answers' => ($this->sheet)('yes', ['tire_chocks' => 'no', 'uniform' => 'na']),
                'remarks' => 'No chocks on board; borrowed at the depot.',
            ])
            ->assertOk()
            ->assertJsonPath('data.dispatch_checklist.checked_by', 'Marco Reyes')
            ->assertJsonPath('data.dispatch_checklist.answers.tire_chocks', 'no');

        $ticket = $this->actingAs($this->admin)->getJson("/api/v1/trips/{$trip['id']}/ticket")->json('data');
        $answers = collect($ticket['checklist'])->flatMap(fn ($s) => $s['items'])->pluck('answer', 'key');

        expect($answers['licence'])->toBe('yes')
            ->and($answers['tire_chocks'])->toBe('no')
            ->and($answers['uniform'])->toBe('na')
            ->and($ticket['checked']['by'])->toBe('Marco Reyes')
            ->and($ticket['checked']['remarks'])->toBe('No chocks on board; borrowed at the depot.')
            ->and($ticket['checked']['at'])->not->toBeNull();
    });

    it('keeps the trip ticket on one page when a checklist was answered in the app', function (): void {
        $trip = ($this->trip)();

        $this->actingAs($this->marco)->postJson("/api/v1/trips/{$trip['id']}/dispatch-checklist", [
            'answers' => ($this->sheet)('yes', ['tire_chocks' => 'no']),
            'remarks' => 'No chocks on board; borrowed at the depot.',
        ])->assertOk();

        $pdf = (string) $this->actingAs($this->admin)->get("/api/v1/trips/{$trip['id']}/ticket.pdf")->assertOk()->getContent();

        expect(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBe(1);
    });

    it('replaces the answers when the sheet is answered again', function (): void {
        $trip = ($this->trip)();
        $url = "/api/v1/trips/{$trip['id']}/dispatch-checklist";

        $this->actingAs($this->marco)->postJson($url, ['answers' => ($this->sheet)('no')])->assertOk();
        $this->actingAs($this->marco)->postJson($url, ['answers' => ($this->sheet)('yes')])->assertOk()
            ->assertJsonPath('data.dispatch_checklist.answers.fuel', 'yes');
    });

    it('wants every line answered, with yes, no or n/a', function (): void {
        $trip = ($this->trip)();
        $url = "/api/v1/trips/{$trip['id']}/dispatch-checklist";

        $partial = ($this->sheet)();
        unset($partial['briefing']);

        $this->actingAs($this->marco)->postJson($url, ['answers' => $partial])
            ->assertUnprocessable()->assertJsonValidationErrors('answers');

        $this->actingAs($this->marco)->postJson($url, ['answers' => ($this->sheet)('yes', ['fuel' => 'maybe'])])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.fuel');
    });

    it('lets a driver answer only their own run', function (): void {
        $other = Driver::create([
            'name' => 'Ana Lim', 'licence_no' => 'H01-00-000009', 'licence_expiry' => '2029-08-31', 'status' => 'available',
        ]);
        $trip = ($this->trip)(['driver_id' => $other->id]);

        $this->actingAs($this->marco)
            ->postJson("/api/v1/trips/{$trip['id']}/dispatch-checklist", ['answers' => ($this->sheet)()])
            ->assertForbidden();
    });

    it('prints empty boxes when nobody has answered', function (): void {
        $trip = ($this->trip)();

        $ticket = $this->actingAs($this->admin)->getJson("/api/v1/trips/{$trip['id']}/ticket")->json('data');

        expect(collect($ticket['checklist'])->flatMap(fn ($s) => $s['items'])->pluck('answer')->unique()->all())->toBe([null])
            ->and($ticket['checked']['at'])->toBeNull();
    });
});
