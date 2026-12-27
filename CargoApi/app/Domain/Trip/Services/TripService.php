<?php

declare(strict_types=1);

namespace App\Domain\Trip\Services;

use App\Domain\Billing\DTO\InvoiceData;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\PaymentService;
use App\Domain\Billing\Services\PricingService;
use App\Domain\Billing\Services\TaxService;
use App\Domain\Delivery\DTO\ProofData;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Delivery\Services\ProofStore;
use App\Domain\Delivery\Services\TripCostPostingService;
use App\Domain\Dispatch\Models\DispatchRecord;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Services\FinanceService;
use App\Domain\Notification\Services\NotificationService;
use App\Domain\Pricing\DTO\QuoteBreakdown;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\Tone;
use App\Domain\Trip\DTO\TripData;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Repositories\TripRepository;
use App\Domain\Trucker\Services\WalletService;
use App\Domain\Vehicle\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class TripService
{
    public function __construct(
        private readonly TripRepository $trips,
        private readonly NotificationService $notifications,
        private readonly FinanceService $finance,
        private readonly PricingService $pricing,
        private readonly BillingService $billing,
        private readonly ProofStore $proofs,
        private readonly WalletService $wallet,
        private readonly RoadDistance $roads,
        private readonly TaxService $tax,
        private readonly PaymentService $payments,
        private readonly TripCostPostingService $costs,
        private readonly OdometerReader $odometers,
        private readonly TripAllowanceCashFlow $allowances,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->trips->paginate($filters, $perPage);
    }

    public function find(string $id): Trip
    {
        return $this->trips->findOrFail($id);
    }

    public function create(TripData $data): Trip
    {
        return DB::transaction(function () use ($data): Trip {
            $trip = $this->trips->create($data);
            $this->fillDriverFromVehicle($trip, $data);
            $this->fillHelpers($trip, $data);
            $this->fillDistance($trip, $data);
            $this->fillTruckSize($trip, $data);
            $this->fillZonePin($trip, $data);
            $quote = $data->customer_rate_id === null ? $this->pricing->primaryBreakdown($trip) : null;
            if ($quote !== null) {
                $this->fillCrewDefaults($trip, $quote);
            }
            $this->fillPrice($trip, $data, $quote);
            $this->syncZoneCrewPay($trip, $data);
            $this->mustBePricedToGoOut($trip);

            DeliveryLog::create([
                'trip_id' => $trip->id,
                'status' => StatusValue::Pending->value,
            ]);

            $this->recordOfficeDeparture($trip);
            if ($trip->totalAllowanceCents() > 0) {
                $this->allowances->sync($trip, startRecording: true);
            }

            return $trip->refresh();
        });
    }

    public function update(Trip $trip, TripData $data): Trip
    {
        return DB::transaction(function () use ($trip, $data): Trip {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());

            if ($trip->isBilled() && $data->wasGiven('status') && $data->status !== $trip->status) {
                $this->unbill($trip);
            }

            $before = clone $trip;
            if ($before->additional_zone_id !== null && $data->wasGiven('helper_ids')) {
                $before->loadMissing('helpers');
            }
            $this->repricing = $trip->isBilled() && $this->pricingMoves($trip, $data);

            try {
                $updated = $this->trips->update($trip, $data);
                $this->fillDriverFromVehicle($updated, $data);
                $this->fillHelpers($updated, $data);
                $this->fillDistance($updated, $data);
                $this->fillTruckSize($updated, $data, $before->vehicle_id);
                $this->fillZonePin($updated, $data);
                $this->fillPrice($updated, $data, customerChanged: $updated->customer_id !== $before->customer_id);
                $this->syncZoneCrewPay($updated, $data, $before);
                $this->mustBePricedToGoOut($updated);
                if ($before->vehicle_id !== null && $updated->vehicle_id !== $before->vehicle_id && ! $data->wasGiven('projected_km_per_litre')) {
                    $updated->update(['projected_km_per_litre' => null]);
                }
            } finally {
                $this->repricing = false;
            }

            $updated->refresh();

            if ($data->status === StatusValue::InTransit) {
                $this->recordOfficeDeparture($updated);
            }

            if ($before->isBilled() && $this->booksMoved($before, $updated)) {
                $this->takeOffTheBooks($before);
                $this->rebook($updated->refresh());
            }

            $this->costs->syncTrip($updated->refresh());

            $previousAllowance = (int) $before->totalAllowanceCents();
            $currentAllowance = (int) $updated->totalAllowanceCents();
            if (($previousAllowance > 0 || $currentAllowance > 0)
                && ($previousAllowance !== $currentAllowance || $before->status !== $updated->status)) {
                $this->allowances->sync($updated, startRecording: $previousAllowance !== $currentAllowance
                    || in_array($before->status, [StatusValue::Pending, StatusValue::Cancelled], true));
            }

            return $updated->refresh();
        });
    }

    /** @param array{driver_salary_cents?: int|null, helper_salary_cents?: int|null} $salaries */
    public function updateCrewSalaries(Trip $trip, array $salaries): Trip
    {
        return DB::transaction(function () use ($trip, $salaries): Trip {
            $locked = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            abort_unless($locked->status === StatusValue::Delivered, 422, 'Only delivered trips can be updated here.');
            $locked->fill($salaries);
            if ($locked->additional_zone_id !== null) {
                $locked->additional_zone_salary_bases = array_diff_key($locked->additional_zone_salary_bases ?? [], $salaries);
            }

            if ($locked->isDirty()) {
                $locked->save();
                $this->costs->syncCrewSalaries($locked);
            }

            return $this->find($locked->getKey());
        });
    }

    private bool $repricing = false;

    private function frozen(Trip $trip): bool
    {
        return $trip->isBilled() && ! $this->repricing;
    }

    private function pricingMoves(Trip $trip, TripData $data): bool
    {
        $differs = static fn (string $key, mixed $now): bool => $data->wasGiven($key) && $data->{$key} != $now;

        $pinned = $trip->zone_pinned ? $trip->pricing_zone_id : null;

        return ($data->wasGiven('price_cents') && $data->price_cents !== $trip->price_cents)
            || $differs('additional_zone_id', $trip->additional_zone_id)
            || $differs('customer_rate_id', $trip->customer_rate_id)
            || ($trip->customer_rate_id !== null && $differs('customer_id', $trip->customer_id))
            || ($data->wasGiven('trip_type') && ($data->trip_type === 'stock_transfer') !== ($trip->trip_type === 'stock_transfer'))
            || $differs('weight_kg', $trip->weight_kg)
            || $differs('distance_total_m', $trip->distance_total_m)
            || $differs('vehicle_id', $trip->vehicle_id)
            || $differs('truck_category_id', $trip->truck_category_id)
            || $differs('truck_size_id', $trip->truck_size_id)
            || $differs('origin_lat', $trip->origin_lat)
            || $differs('origin_lng', $trip->origin_lng)
            || $differs('destination_lat', $trip->destination_lat)
            || $differs('destination_lng', $trip->destination_lng)
            || (($data->trip_type ?? $trip->trip_type) !== 'stock_transfer'
                && $data->wasGiven('pricing_zone_id') && ($data->pricing_zone_id ?: null) !== $pinned);
    }

    private function booksMoved(Trip $before, Trip $after): bool
    {
        return (int) $before->price_cents !== (int) $after->price_cents
            || $before->vehicle_id !== $after->vehicle_id
            || $before->customer_id !== $after->customer_id;
    }

    private function mustBePricedToGoOut(Trip $trip): void
    {
        if (in_array($trip->status, [StatusValue::Pending, StatusValue::Cancelled], true)) {
            return;
        }

        PricingService::mustBePriced($trip);
    }

    public function request(TripData $data): Trip
    {
        $trip = $this->create(TripData::fromArray([
            ...$data->persistable(),
            'status' => StatusValue::Pending->value,
        ]));

        $customer = $trip->customer?->name;

        $this->notifications->pushToRoles(
            roles: [Role::Administrator, Role::Dispatcher],
            icon: 'shipments',
            title: 'New delivery request',
            detail: trim("{$trip->reference} · {$trip->origin} → {$trip->destination}"
                .($customer === null ? '' : " · {$customer}")),
            tone: Tone::Warning,
        );

        return $trip;
    }

    public function confirm(Trip $trip, TripData $data): Trip
    {
        $confirmed = DB::transaction(function () use ($trip, $data): Trip {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            abort_unless($trip->status === StatusValue::Pending, 422,
                "Only a request waiting to be confirmed can be confirmed. This run is {$trip->status->value}.");

            $previousVehicleId = $trip->vehicle_id;
            $updated = $this->trips->update($trip, $data);
            $this->fillDriverFromVehicle($updated, $data);
            $this->fillHelpers($updated, $data);
            $this->fillDistance($updated, $data);
            $this->fillTruckSize($updated, $data, $previousVehicleId);
            $this->fillZonePin($updated, $data);
            $this->fillPrice($updated, $data);

            PricingService::mustBePriced($updated);
            if ($updated->totalAllowanceCents() > 0) {
                $this->allowances->sync($updated, startRecording: true);
            }

            return $updated->refresh();
        });

        if ($confirmed->driver?->user_id !== null) {
            $this->notifications->push(
                icon: 'shipments',
                title: 'Delivery assigned to you',
                detail: "{$confirmed->reference} · {$confirmed->origin} → {$confirmed->destination}",
                tone: Tone::Info,
                userId: $confirmed->driver->user_id,
            );
        }

        return $confirmed;
    }

    private function fillDriverFromVehicle(Trip $trip, TripData $data): void
    {
        if ($data->wasGiven('driver_id') || $trip->driver_id !== null || $trip->vehicle_id === null) {
            return;
        }

        if (! $data->wasGiven('vehicle_id') && ! $trip->wasRecentlyCreated) {
            return;
        }

        $assigned = Vehicle::query()->whereKey($trip->vehicle_id)->value('driver_id');

        if ($assigned !== null) {
            $trip->forceFill(['driver_id' => $assigned])->save();
        }
    }

    private function fillHelpers(Trip $trip, TripData $data): void
    {
        if ($data->wasGiven('helper_ids')) {
            $trip->setHelpers($data->helper_ids ?? []);
        }
    }

    private function fillDistance(Trip $trip, TripData $data): void
    {
        if ($data->wasGiven('distance_total_m') && (int) $data->distance_total_m > 0) {
            $trip->forceFill(['distance_source' => 'manual'])->save();

            return;
        }

        $pinsMoved = $trip->wasRecentlyCreated
            || $trip->wasChanged(['origin_lat', 'origin_lng', 'destination_lat', 'destination_lng']);

        if ($data->wasGiven('distance_total_m') && ! $trip->isMapped() && $trip->distance_source !== null) {
            $trip->forceFill(['distance_source' => null])->save();
        }

        if (! $trip->isMapped() || ($trip->distance_total_m > 0 && ! $pinsMoved)) {
            return;
        }

        $measured = $this->roads->between(
            (float) $trip->origin_lat,
            (float) $trip->origin_lng,
            (float) $trip->destination_lat,
            (float) $trip->destination_lng,
        );

        $trip->forceFill([
            'distance_total_m' => $measured['metres'],
            'distance_source' => $measured['source'],
        ])->save();
    }

    private function fillZonePin(Trip $trip, TripData $data): void
    {
        if ($trip->trip_type === 'stock_transfer') {
            if ($trip->pricing_zone_id !== null || $trip->zone_pinned) {
                $trip->forceFill(['pricing_zone_id' => null, 'zone_pinned' => false])->save();
            }

            return;
        }

        if (! $data->wasGiven('pricing_zone_id') || $this->frozen($trip)) {
            return;
        }

        $pinned = $data->pricing_zone_id !== null && $data->pricing_zone_id !== '';

        if ((bool) $trip->zone_pinned !== $pinned) {
            $trip->forceFill(['zone_pinned' => $pinned])->save();
        }
    }

    private function fillTruckSize(Trip $trip, TripData $data, ?string $previousVehicleId = null): void
    {
        if ($this->frozen($trip) || (! $data->wasGiven('vehicle_id') && ! $data->wasGiven('truck_category_id') && ! $data->wasGiven('truck_size_id'))) {
            return;
        }

        $vehicle = $trip->vehicle_id === null
            ? null
            : Vehicle::query()->whereKey($trip->vehicle_id)->first(['truck_category_id', 'truck_size_id', 'chiller_profile']);
        $profile = $vehicle?->chiller_profile;
        if (! $data->wasGiven('vehicle_id') && $profile === null) {
            return;
        }

        if (! $data->wasGiven('truck_category_id') && $vehicle?->truck_category_id !== null
            && ($trip->vehicle_id !== $previousVehicleId || $trip->truck_category_id === null)) {
            $trip->truck_category_id = $vehicle->truck_category_id;
        }

        if (! $data->wasGiven('truck_size_id') || $profile !== null) {
            $category = $trip->truck_category_id ?? $vehicle?->truck_category_id;
            $usesChiller = $category !== null && $category === ($profile['truck_category_id'] ?? null);
            $trip->truck_size_id = $usesChiller ? $profile['truck_size_id'] : $vehicle?->truck_size_id;
        }

        if ($trip->isDirty(['truck_category_id', 'truck_size_id'])) {
            $trip->save();
        }
    }

    private function fillCrewDefaults(Trip $trip, QuoteBreakdown $quote): void
    {
        if ($trip->driver_id !== null && $trip->driver_salary_cents === null && $quote->driverSalaryCents !== null) {
            $designatedDriverId = $trip->vehicle()->value('driver_id');

            if ($trip->driver_id !== $designatedDriverId) {
                $trip->driver_salary_cents = $quote->driverSalaryCents;
            }
        }

        $helperCount = count(array_diff($trip->helperIds(), [$trip->driver_id]));
        if ($quote->helperSalaryCents !== null && $trip->helper_salary_cents === null && $helperCount > 0) {
            $trip->helper_salary_cents = $quote->helperSalaryCents * $helperCount;
        }

        if ($trip->totalAllowanceCents() === null) {
            $trip->allowance_cents = $quote->allowanceCents;
        }

        if ($trip->isDirty()) {
            $trip->save();
        }
    }

    private function syncZoneCrewPay(Trip $trip, TripData $data, ?Trip $before = null): void
    {
        if ($trip->additional_zone_id === null && $before?->additional_zone_id === null) {
            return;
        }

        // Keep the original nullable amounts so removing a zone restores contract pay too.
        $bases = $before?->additional_zone_salary_bases ?? [
            'driver_salary_cents' => $trip->driver_salary_cents,
            'helper_salary_cents' => $trip->helper_salary_cents,
            'allowance_cents' => $trip->allowance_cents,
        ];
        foreach (array_keys($bases) as $field) {
            if ($data->wasGiven($field) && ($before !== null || $data->{$field} !== null)) {
                unset($bases[$field]); // An explicitly entered amount is the final total.
            }
        }

        if ($trip->additional_zone_id !== $before?->additional_zone_id
            || $trip->driver_id !== $before?->driver_id || $trip->vehicle_id !== $before?->vehicle_id
            || $trip->truck_size_id !== $before?->truck_size_id || $trip->truck_category_id !== $before?->truck_category_id
            || $trip->weight_kg !== $before?->weight_kg
            || ($data->wasGiven('helper_ids') && count($before->helperIds()) !== count($trip->helperIds()))) {
            $extra = $this->pricing->additionalZone($trip);
            $driverEligible = $trip->driver_id !== null && $trip->vehicle()->value('driver_id') !== $trip->driver_id;
            $helpers = count(array_diff($trip->helperIds(), [$trip->driver_id]));
            foreach ($bases as $field => $base) {
                $amount = match ($field) {
                    'driver_salary_cents' => $driverEligible ? $extra?->driverSalaryCents : null,
                    'helper_salary_cents' => $helpers && $extra?->helperSalaryCents !== null ? $helpers * $extra->helperSalaryCents : null,
                    'allowance_cents' => $extra?->allowanceCents,
                };
                $trip->{$field} = $amount === null ? $base : (int) $base + $amount;
            }
        }
        $trip->additional_zone_salary_bases = $trip->additional_zone_id === null ? null : $bases;
        if ($trip->isDirty()) {
            $trip->save();
        }
    }

    private function fillPrice(Trip $trip, TripData $data, ?QuoteBreakdown $quote = null, bool $customerChanged = false): void
    {
        if ($this->frozen($trip)) {
            return;
        }

        $given = $data->wasGiven('price_cents');

        if ($given && $data->price_cents !== null) {
            if ($data->customer_rate_id !== null) {
                throw ValidationException::withMessages(['customer_rate_id' => 'Choose a customer rate or enter a custom price.']);
            }

            $extra = $this->pricing->additionalZone($trip)?->cents ?? 0;
            $trip->forceFill([
                'price_cents' => $data->price_cents + $extra,
                'additional_zone_cents' => $extra,
                'pricing_source' => 'manual',
                'pricing_note' => null,
                'pricing_bracket_id' => null,
                'customer_rate_id' => null,
                'customer_rate_label' => null,
                'fuel_adjustment_bp' => 0,
                'fuel_surcharge_cents' => 0,
                'diesel_price_cents' => null,
            ])->save();

            return;
        }

        $rateId = $data->customer_rate_id;
        if ($rateId !== null && ($rateId !== $trip->customer_rate_id || $customerChanged || $trip->trip_type === 'stock_transfer')) {
            $this->applyCustomerRate($trip, $rateId);

            return;
        }

        if ($trip->customer_rate_id !== null) {
            $useDefault = $given || $customerChanged || $trip->trip_type === 'stock_transfer'
                || ($data->wasGiven('customer_rate_id') && $rateId === null);

            if (! $useDefault) {
                $this->refreshAdditionalCharge($trip);
                if ($trip->pricing_zone_id !== null || $trip->zone_pinned) {
                    $trip->forceFill(['pricing_zone_id' => null, 'zone_pinned' => false])->save();
                }

                return;
            }

            $trip->forceFill(['pricing_source' => null, 'customer_rate_id' => null, 'customer_rate_label' => null]);
        }

        if ($given) {
            $trip->pricing_source = null;
        }

        if ($trip->isManuallyPriced()) {
            $this->refreshAdditionalCharge($trip);

            return;
        }

        $quote = $quote === null
            ? $this->pricing->breakdown($trip)
            : $this->pricing->includeAdditionalZone($trip, $quote);

        $trip->forceFill([
            'price_cents' => $quote->cents,
            'currency' => $trip->currency ?? $quote->currency,
            ...$quote->traceColumns(),
        ])->save();
    }

    private function refreshAdditionalCharge(Trip $trip): void
    {
        // Manual and booked customer prices already include the previous charge.
        $previous = (int) $trip->additional_zone_cents;
        $extra = $this->pricing->additionalZone($trip)?->cents ?? 0;
        if ($extra !== $previous) {
            $trip->forceFill([
                'price_cents' => $trip->price_cents - $previous + $extra,
                'additional_zone_cents' => $extra,
            ])->save();
        }
    }

    private function applyCustomerRate(Trip $trip, string $rateId): void
    {
        if (! config('cargo.customer_pricing_enabled')) {
            throw ValidationException::withMessages(['customer_rate_id' => 'Choose a company pricing zone for this trip.']);
        }

        if ($trip->trip_type === 'stock_transfer') {
            throw ValidationException::withMessages(['customer_rate_id' => 'Stock transfers use their own pricing.']);
        }

        $rate = CustomerRate::query()->bookable()->where('customer_id', $trip->customer_id)->find($rateId);
        if ($rate === null) {
            throw ValidationException::withMessages(['customer_rate_id' => 'Choose a rate from the selected customer’s current rate card.']);
        }

        $quote = $this->pricing->breakdownForCustomerRate(
            $rate, (int) $trip->distance_total_m, (int) $trip->weight_kg, $trip->truck_category_id, $trip->truck_size_id,
        );
        if ($quote->cents === null) {
            throw ValidationException::withMessages(['customer_rate_id' => $quote->reason]);
        }

        $quote = $this->pricing->includeAdditionalZone($trip, $quote);
        if ($trip->wasRecentlyCreated) {
            $this->fillCrewDefaults($trip, $quote);
        }

        $trip->forceFill([
            'customer_rate_id' => $rate->id,
            'customer_rate_label' => $rate->label,
            'additional_zone_cents' => $quote->additionalZoneCents,
            'price_cents' => $quote->cents,
            'currency' => $this->pricing->currency(),
            'pricing_source' => PricingService::CUSTOMER_RATE_SOURCE,
            'pricing_note' => null,
            'pricing_zone_id' => null,
            'pricing_bracket_id' => null,
            'zone_pinned' => false,
            'fuel_adjustment_bp' => $quote->fuelAdjustmentBp,
            'fuel_surcharge_cents' => $quote->fuelSurchargeCents,
            'diesel_price_cents' => $quote->dieselCents,
        ])->save();
    }

    public function delete(Trip $trip): void
    {
        DB::transaction(function () use ($trip): void {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            if ($trip->isBilled()) {
                $this->unbill($trip, 'it cannot be deleted. Remove the payment first to delete it.');
            }

            $this->trips->delete($trip);
            $this->costs->syncTrip($trip);
            if ($trip->totalAllowanceCents() > 0) {
                $this->allowances->sync($trip, startRecording: false);
            }
        });
    }

    private function unbill(Trip $trip, string $refusal = 'it must stay delivered. Remove the payment first to change its status.'): void
    {
        $invoice = Invoice::query()
            ->where('trip_id', $trip->id)
            ->where('direction', InvoiceDirection::Receivable->value)
            ->first();

        $paid = $invoice === null ? 0 : (int) $invoice->allocations()->sum('amount_cents');

        abort_if(
            $paid > 0,
            422,
            "{$trip->reference} already has payments on {$invoice?->number}, so {$refusal}",
        );

        $this->takeOffTheBooks($trip);

        if ($invoice !== null && $invoice->status !== StatusValue::Cancelled) {
            $this->billing->update($invoice, InvoiceData::fromArray(['status' => StatusValue::Cancelled->value]));
        }

        DeliveryLog::query()->where('trip_id', $trip->id)->update([
            'delivered_at' => null,
            'receiver_name' => null,
            'status' => StatusValue::Pending->value,
        ]);

        $this->costs->syncTrip($trip);

        $trip->dispatchRecord?->update(['arrived_at' => null, 'status' => StatusValue::InTransit->value]);

        if ((int) $trip->driver?->trips_completed > 0) {
            $trip->driver->decrement('trips_completed');
        }

        $trip->forceFill(['billed_at' => null])->save();
    }

    private function takeOffTheBooks(Trip $trip): void
    {
        $ownerShare = $this->wallet->unsettleTrip($trip);

        if ($trip->vehicle_id !== null && ! $trip->hauledByPartner()) {
            $this->finance->takeBackTripIncome(
                vehicleId: $trip->vehicle_id,
                date: $trip->billed_at,
                incomeCents: $this->tax->on((int) $trip->price_cents, $trip->customer)->net_cents,
                ownerShareCents: $ownerShare,
            );
        }
    }

    public function applyBillingFuelQuote(Trip $trip, QuoteBreakdown $quote): void
    {
        $posted = $trip->isBilled();
        if ($posted) {
            $this->takeOffTheBooks($trip);
        }

        $trip->forceFill(['price_cents' => $quote->cents, ...$quote->traceColumns()])->save();
        if ($posted) {
            $this->rebook($trip);
        }
        $this->costs->syncTrip($trip);
    }

    private function rebook(Trip $trip): void
    {
        $at = $trip->billed_at;

        $this->postToTheBooks($trip, $at);

        $invoice = Invoice::withTrashed()
            ->where('trip_id', $trip->id)
            ->where('direction', InvoiceDirection::Receivable->value)
            ->first();

        $collectible = $trip->collectedByCarrier() && $trip->customer_id !== null && (int) $trip->price_cents > 0;

        if ($invoice === null) {
            if ($collectible) {
                $this->billing->raiseForTrip($trip, $at);
            }

            return;
        }

        if ($invoice->trashed()) {
            return;
        }

        $paid = (int) $invoice->allocations()->sum('amount_cents');

        if (! $collectible) {
            abort_if($paid > 0, 422, "{$invoice->number} already has payments against it, so this run must keep a customer and a price. Remove the payment first.");

            $this->billing->delete($invoice);

            return;
        }

        abort_if(
            $paid > 0 && $invoice->customer_id !== $trip->customer_id,
            422,
            "{$invoice->number} already has payments from its customer, so the run cannot move to another customer. Remove the payment first.",
        );

        $this->billing->update($invoice, InvoiceData::fromArray([
            'customer_id' => $trip->customer_id,
            'amount_cents' => (int) $trip->price_cents,
            'currency' => $trip->currency ?? $invoice->currency,
        ]));
    }

    /**
     * @param  array{amount_cents?: int|null, paid_on?: string|null, method?: string|null, reference?: string|null}  $payment
     *
     * @throws ValidationException
     */
    public function recordPayment(Trip $trip, array $payment, ?int $userId = null): ?Payment
    {
        $invoice = Invoice::query()
            ->where('trip_id', $trip->id)
            ->where('direction', InvoiceDirection::Receivable->value)
            ->first();

        if ($invoice === null) {
            throw ValidationException::withMessages([
                'payment_status' => ["{$trip->reference} has no invoice to pay. It needs a customer and a price, and must be booked through Cargo Rush."],
            ]);
        }

        $balance = $invoice->balanceCents();

        if ($balance <= 0 && ! isset($payment['amount_cents'])) {
            return null;
        }

        $delivered = DeliveryLog::query()->where('trip_id', $trip->id)->value('delivered_at');
        $details = [
            'paid_on' => $payment['paid_on'] ?? ($delivered === null ? now() : Carbon::parse($delivered))->toDateString(),
            'method' => $payment['method'] ?? 'bank_transfer',
            'reference' => $payment['reference'] ?? null,
        ];

        if (! isset($payment['amount_cents'])) {
            return $this->payments->settle($invoice, $details, $userId);
        }

        $amount = (int) $payment['amount_cents'];

        return $this->payments->record(
            [
                'customer_id' => $invoice->customer_id,
                'direction' => $invoice->direction->value,
                'amount_cents' => $amount,
                'currency' => $invoice->currency,
                ...$details,
            ],
            [['invoice_id' => $invoice->id, 'amount_cents' => $amount]],
            $userId,
        );
    }

    public function dispatch(Trip $trip, string $location): DispatchRecord
    {
        return DB::transaction(function () use ($trip, $location): DispatchRecord {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            PricingService::mustBePriced($trip);
            $wasUnbooked = in_array($trip->status, [StatusValue::Pending, StatusValue::Cancelled], true);
            $trip->update(['status' => StatusValue::InTransit->value]);
            if ($wasUnbooked && $trip->totalAllowanceCents() > 0) {
                $this->allowances->sync($trip, startRecording: true);
            }

            return DispatchRecord::updateOrCreate(
                ['trip_id' => $trip->id],
                [
                    'vehicle_id' => $trip->vehicle_id,
                    'dispatched_at' => now(),
                    'location' => $location,
                    'status' => StatusValue::InTransit->value,
                ],
            );
        });
    }

    private function recordOfficeDeparture(Trip $trip): void
    {
        if ($trip->status !== StatusValue::InTransit) {
            return;
        }

        $dispatch = $trip->dispatchRecord()->first();
        if ($dispatch !== null) {
            $dispatch->update([
                'vehicle_id' => $trip->vehicle_id,
                'arrived_at' => null,
                'status' => StatusValue::InTransit->value,
            ]);

            return;
        }

        $this->dispatch($trip, $trip->pickup_place ?: $trip->origin);
    }

    public function complete(Trip $trip, ProofData $proof, ?CarbonInterface $at = null): Trip
    {
        return DB::transaction(function () use ($trip, $proof, $at): Trip {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->getKey());
            abort_if($trip->status === StatusValue::Delivered, 422, "{$trip->reference} has already been delivered.");
            PricingService::mustBePriced($trip);
            $now = $at ?? now();

            $wasUnbooked = in_array($trip->status, [StatusValue::Pending, StatusValue::Cancelled], true);
            $trip->update(['status' => StatusValue::Delivered->value]);
            if ($wasUnbooked && $trip->totalAllowanceCents() > 0) {
                $this->allowances->sync($trip, startRecording: true);
            }

            $log = DeliveryLog::firstOrNew(['trip_id' => $trip->id]);

            $log->fill([
                'delivered_at' => $log->delivered_at ?? $now,
                'receiver_name' => $proof->receiver_name !== null && in_array($trip->trip_type, ['stock_transfer', 'special'], true)
                    ? mb_strtoupper($proof->receiver_name)
                    : $proof->receiver_name,
                'status' => StatusValue::Delivered->value,
            ]);

            $path = $this->proofs->store($proof->photo);

            if ($path !== null) {
                $log->pod_image_path = $path;
            }

            $log->save();

            $trip->dispatchRecord?->update([
                'arrived_at' => $now,
                'status' => StatusValue::Delivered->value,
            ]);

            $trip->driver?->increment('trips_completed');

            $this->putOnTheBooks($trip->refresh(), $now);

            $this->costs->sync($log);

            return $trip->refresh();
        });
    }

    private function putOnTheBooks(Trip $trip, CarbonInterface $at): ?Invoice
    {
        if ($trip->isBilled()) {
            return $trip->invoice;
        }

        $this->postToTheBooks($trip, $at);

        $invoice = $trip->collectedByCarrier()
            ? $this->billing->reopenForTrip($trip, $at) ?? $this->billing->raiseForTrip($trip, $at)
            : null;

        $trip->forceFill(['billed_at' => $at])->save();

        return $invoice;
    }

    private function postToTheBooks(Trip $trip, CarbonInterface $at): void
    {
        $partnerShare = $this->wallet->settleTrip($trip, $at);

        $ownerShare = $trip->hauledByPartner()
            ? null
            : $this->wallet->settleOwnerShare($trip, $at);

        if ($trip->vehicle_id !== null && ! $trip->hauledByPartner()) {
            $this->finance->creditTripIncome(
                vehicleId: $trip->vehicle_id,
                plate: $trip->vehicle?->plate,
                tripId: $trip->id,
                route: "{$trip->origin} → {$trip->destination}",
                date: $at,
                incomeCents: $this->tax->on((int) $trip->price_cents, $trip->customer)->net_cents,
                customerId: $trip->customer_id,
                driverId: $trip->driver_id,
                helperIds: $trip->helperIds(),
                ownerShareCents: $ownerShare === null ? 0 : abs($ownerShare->amount_cents),
            );
        }
    }

    public function reconcileOverdue(): int
    {
        return Trip::query()
            ->whereNotNull('eta')
            ->where('eta', '<', now())
            ->whereIn('status', [StatusValue::InTransit->value, StatusValue::Assigned->value])
            ->update(['status' => StatusValue::Overdue->value]);
    }

    public function releaseDueTrips(): int
    {
        $released = 0;
        foreach ($this->trips->dueScheduled() as $trip) {
            $released += (int) DB::transaction(function () use ($trip): bool {
                // A driver can start the due trip while this job is processing its list.
                $fresh = Trip::query()->whereKey($trip->id)
                    ->where('status', StatusValue::Scheduled->value)
                    ->where('scheduled_at', '<=', now())
                    ->lockForUpdate()->first();

                if ($fresh === null) {
                    return false;
                }

                $fresh->update(['status' => StatusValue::Assigned->value]);
                if ($fresh->driver?->user_id !== null) {
                    $this->notifications->push(
                        icon: 'shipments',
                        title: 'Delivery ready to start',
                        detail: "{$fresh->reference} · {$fresh->origin} → {$fresh->destination}",
                        tone: Tone::Info,
                        userId: $fresh->driver->user_id,
                    );
                }

                return true;
            });
        }

        return $released;
    }

    public function startForDriver(string $driverId, Trip $trip, ?string $location, UploadedFile $odometerPhoto): Trip
    {
        $this->ensureDriverCanStart($trip, $driverId);
        $km = $this->odometers->read($odometerPhoto, 'odometer_photo');
        $photoPath = null;

        try {
            return DB::transaction(function () use ($driverId, $trip, $location, $odometerPhoto, $km, &$photoPath): Trip {
                // Serialize starts for the same driver, even when they target different trips.
                Driver::query()->lockForUpdate()->findOrFail($driverId);
                $trip = Trip::query()->lockForUpdate()->findOrFail($trip->id);
                $this->ensureDriverCanStart($trip, $driverId);

                $dispatch = $this->dispatch($trip, $location ?? $trip->pickup_place ?? $trip->origin);
                $photoPath = $this->storeOdometerPhoto($trip, $odometerPhoto);
                $dispatch->update(['odometer_photo_path' => $photoPath]);
                $trip->update(['start_odometer_km' => $km, 'end_odometer_km' => null, 'end_odometer_photo_path' => null]);

                return $trip->refresh();
            });
        } catch (Throwable $exception) {
            if (is_string($photoPath)) {
                Storage::disk('local')->delete($photoPath);
            }

            throw $exception;
        }
    }

    private function ensureDriverCanStart(Trip $trip, string $driverId): void
    {
        abort_unless($trip->driver_id === $driverId, 403, 'That run is not assigned to you.');
        $due = $trip->status === StatusValue::Scheduled && $trip->scheduled_at?->lte(now());
        abort_unless(
            $trip->status === StatusValue::Assigned || $due,
            422,
            $trip->status === StatusValue::Pending
                ? 'That request has not been confirmed by the office yet.'
                : ($trip->status === StatusValue::Scheduled
                    ? 'This run can start at its scheduled time.'
                    : "Only confirmed work can be started. This run is {$trip->status->value}."),
        );
        abort_if($this->currentForDriver($driverId) !== null, 422, 'Finish the run you are on before starting another.');
        PricingService::mustBePriced($trip);
    }

    public function deliverForDriver(string $driverId, ProofData $proof, ?UploadedFile $odometerPhoto, ?string $tripId): Trip
    {
        $trip = $this->currentForDriver($driverId);

        abort_if(
            $trip === null,
            422,
            'You have no trip in transit. A trip has to be dispatched before it can be delivered.',
        );

        abort_unless($tripId === null || $tripId === $trip->id, 422, 'This is no longer your current trip. Refresh Trips and try again.');
        PricingService::mustBePriced($trip);

        $field = 'end_odometer_photo';
        $startPhoto = $trip->dispatchRecord?->odometer_photo_path;
        if ($odometerPhoto === null && ($trip->start_odometer_km !== null || $startPhoto !== null)) {
            throw ValidationException::withMessages([$field => 'Add a photo of the ending odometer before confirming delivery.']);
        }
        if ($odometerPhoto !== null && $startPhoto !== null) {
            $original = Storage::disk('local')->get($startPhoto);
            if ($original !== null && $original === $odometerPhoto->get()) {
                throw ValidationException::withMessages([$field => 'Take a new photo of the odometer at delivery.']);
            }
        }

        $km = $odometerPhoto === null ? null : $this->odometers->read($odometerPhoto, $field);
        $photoPath = null;

        try {
            return DB::transaction(function () use ($trip, $driverId, $proof, $odometerPhoto, $km, $field, &$photoPath): Trip {
                Driver::query()->lockForUpdate()->findOrFail($driverId);
                $fresh = Trip::query()->lockForUpdate()->findOrFail($trip->id);
                abort_unless(
                    $fresh->driver_id === $driverId && $fresh->status === StatusValue::InTransit
                        && $fresh->start_odometer_km === $trip->start_odometer_km,
                    422,
                    'This trip changed while you were submitting. Refresh Trips and try again.',
                );

                if ($odometerPhoto !== null) {
                    if ($fresh->start_odometer_km !== null && $km < $fresh->start_odometer_km) {
                        throw ValidationException::withMessages([$field => 'The ending odometer is lower than the starting reading. Check the display and take another photo.']);
                    }
                    $photoPath = $this->storeOdometerPhoto($fresh, $odometerPhoto);
                    $fresh->update(['end_odometer_km' => $km, 'end_odometer_photo_path' => $photoPath]);
                }

                return $this->complete($fresh, $proof);
            });
        } catch (Throwable $exception) {
            if ($photoPath !== null) {
                Storage::disk('local')->delete($photoPath);
            }

            throw $exception;
        }
    }

    private function storeOdometerPhoto(Trip $trip, UploadedFile $photo): string
    {
        $path = $photo->store('trip-odometers/'.$trip->id, 'local');
        abort_if($path === false, 503, 'The odometer photo could not be saved. Please try again.');

        return $path;
    }

    public function currentForDriver(string $driverId): ?Trip
    {
        return $this->trips->currentForDriver($driverId);
    }

    public function pendingForDriver(string $driverId): Collection
    {
        return $this->trips->queuedForDriver($driverId, [StatusValue::Assigned->value]);
    }

    public function upcomingForDriver(string $driverId): Collection
    {
        return $this->trips->queuedForDriver($driverId, [StatusValue::Scheduled->value]);
    }
}
