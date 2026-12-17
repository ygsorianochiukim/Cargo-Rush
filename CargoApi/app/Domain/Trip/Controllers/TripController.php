<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Customer\DTO\CustomerData;
use App\Domain\Customer\Models\Customer;
use App\Domain\Customer\Services\CustomerService;
use App\Domain\Delivery\DTO\ProofData;
use App\Domain\Finance\Services\OwnerDocumentEmails;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Printing\Services\PrintRenderer;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\DTO\TripData;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Requests\ConfirmTripRequest;
use App\Domain\Trip\Requests\DeliverTripRequest;
use App\Domain\Trip\Requests\TripRequest;
use App\Domain\Trip\Resources\TripResource;
use App\Domain\Trip\Services\TripAnalyzer;
use App\Domain\Trip\Services\TripCostService;
use App\Domain\Trip\Services\TripFuelProjection;
use App\Domain\Trip\Services\TripHistoryService;
use App\Domain\Trip\Services\TripService;
use App\Domain\Trip\Services\TripTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TripController extends ApiController
{
    public function __construct(
        private readonly TripService $trips,
        private readonly CustomerService $customers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->trips->paginate($this->filters($request), $this->perPage($request));

        return $this->collection(TripResource::collection($page), $page);
    }

    public function show(Trip $trip): JsonResponse
    {
        return $this->item(new TripResource($trip->loadMissing('dispatchRecord')));
    }

    public function analyze(Request $request, TripAnalyzer $analyzer): JsonResponse
    {
        $draft = $request->validate([
            'origin' => ['nullable', 'string', 'max:160'],
            'origin_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'origin_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'destination' => ['nullable', 'string', 'max:160'],
            'destination_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'destination_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'trip_type' => ['required', 'in:normal,stock_transfer,special'],
            'store_ids' => ['sometimes', 'array', 'list', 'max:50'],
            'store_ids.*' => ['required', 'ulid'],
            'pre_trip_odometer_km' => ['nullable', 'integer', 'between:0,9999999'],
            'distance_km' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
            'vehicle_id' => ['nullable', 'ulid'],
            'include_ai' => ['sometimes', 'boolean'],
            ...TripFuelProjection::inputRules(),
        ]);

        return $this->payload($analyzer->analyze($draft));
    }

    public function history(Trip $trip, TripHistoryService $history): JsonResponse
    {
        return $this->payload($history->for($trip));
    }

    public function costs(Trip $trip, TripCostService $costs): JsonResponse
    {
        return $this->payload($costs->for($trip));
    }

    public function ticket(Trip $trip, TripTicketService $tickets): JsonResponse
    {
        return $this->payload($tickets->build($trip));
    }

    public function emailPrintedTicket(Request $request, Trip $trip, OwnerDocumentEmails $emails): JsonResponse
    {
        $validated = $request->validate(['print_id' => ['required', 'uuid']]);

        return $this->payload(['status' => $emails->queueTicket($trip, $validated['print_id'])]);
    }

    public function ticketPdf(
        Trip $trip,
        TripTicketService $tickets,
        TripTicketPrintable $front,
        PrintRenderer $renderer,
    ): Response {
        $ticket = $tickets->build($trip);

        return $renderer->download(
            $front,
            $front->data($ticket),
            'trip-ticket-'.$ticket['trip']['reference'].'.pdf',
        );
    }

    public function store(TripRequest $request): JsonResponse
    {
        $trip = DB::transaction(function () use ($request): Trip {
            $this->registerNewCustomer($request);

            if (! $this->isPastDelivery($request)) {
                return $this->trips->create($request->toData());
            }

            return $this->recordPayment($request, $this->recordDelivery($request, $this->trips->create($this->asAssigned($request))));
        });

        return $this->item(new TripResource($trip->loadMissing('dispatchRecord:trip_id,dispatched_at')), status: 201);
    }

    public function update(TripRequest $request, Trip $trip): JsonResponse
    {
        $updated = DB::transaction(function () use ($request, $trip): Trip {
            if ($request->hasAny([
                'trip_type', 'store_ids', 'store_description', 'warehouse_name', 'pre_trip_odometer_km',
                'vehicle_id', 'projected_km_per_litre', 'customer_id', 'new_customer', 'customer_rate_id',
            ])) {
                $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
                $request->route()->setParameter('trip', $trip);
            }

            $this->registerNewCustomer($request);

            if (! $this->isPastDelivery($request) || $trip->status === StatusValue::Delivered) {
                return $this->recordPayment($request, $this->trips->update($trip, $request->toData()));
            }

            return $this->recordPayment($request, $this->recordDelivery($request, $this->trips->update($trip, $this->asAssigned($request))));
        });

        return $this->item(new TripResource($updated->loadMissing('dispatchRecord:trip_id,dispatched_at')));
    }

    public function updateDeliveryStores(TripRequest $request, Trip $trip): JsonResponse
    {
        DB::transaction(function () use ($request, $trip): void {
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            $locked->update(['delivery_stops' => $request->deliveryStops($locked)]);
        });

        return $this->item(new TripResource($this->trips->find($trip->getKey())));
    }

    public function updateCrewSalaries(Request $request, Trip $trip): JsonResponse
    {
        $salaries = $request->validate([
            'driver_salary_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'helper_salary_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ]);
        abort_if($salaries === [], 422, 'Provide a driver salary or total helper salary to update.');

        return $this->item(new TripResource($this->trips->updateCrewSalaries($trip, $salaries)));
    }

    private function registerNewCustomer(TripRequest $request): void
    {
        $fields = $request->newCustomer();

        if ($fields === null) {
            return;
        }

        $existing = Customer::query()
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($fields['name']))])
            ->value('id');

        $request->useCustomer($existing ?? $this->customers->create(CustomerData::fromArray($fields))->id);
    }

    private function isPastDelivery(TripRequest $request): bool
    {
        return $request->input('status') === StatusValue::Delivered->value;
    }

    private function asAssigned(TripRequest $request): TripData
    {
        return TripData::fromArray([...$request->payload(), 'status' => StatusValue::Assigned->value]);
    }

    private function recordDelivery(TripRequest $request, Trip $trip): Trip
    {
        $at = $request->filled('delivered_at')
            ? Carbon::parse($request->input('delivered_at'))
            : $trip->scheduled_at;

        return $this->trips->complete(
            $trip,
            new ProofData(receiver_name: $request->string('receiver_name')->value() ?: 'Recorded by the office'),
            $at,
        );
    }

    private function recordPayment(TripRequest $request, Trip $trip): Trip
    {
        $payment = $request->payment();

        if ($payment !== null && $trip->status === StatusValue::Delivered) {
            $this->trips->recordPayment($trip, $payment, $request->user()?->id);
        }

        return $trip->refresh();
    }

    public function destroy(Trip $trip): JsonResponse
    {
        $this->trips->delete($trip);

        return $this->noContent();
    }

    public function confirm(ConfirmTripRequest $request, Trip $trip): JsonResponse
    {
        return $this->item(new TripResource($this->trips->confirm($trip, $request->toData())));
    }

    public function dispatchTrip(Request $request, Trip $trip): JsonResponse
    {
        $validated = $request->validate([
            'location' => ['required', 'string', 'max:160'],
        ]);

        $this->trips->dispatch($trip, $validated['location']);

        return $this->item(new TripResource($trip->refresh()->loadMissing('dispatchRecord:trip_id,dispatched_at')));
    }

    public function complete(DeliverTripRequest $request, Trip $trip): JsonResponse
    {
        return $this->item(new TripResource($this->trips->complete($trip, $request->toProof())));
    }
}
