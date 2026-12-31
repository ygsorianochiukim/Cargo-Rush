<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Delivery\Models\DeliveryFuelEntry;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Models\Truck;
use App\Domain\Fuel\Models\FuelRecord;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Trucker\Services\WalletService;
use App\Domain\Vehicle\Models\MaintenanceJob;
use App\Domain\Vehicle\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OwnerPayablesService
{
    public const FIRST_PORTAL_CUTOFF = '2026-12-06';

    public const SETTLE_AT = '/payables/owners';

    public const UNPAID = 'unpaid';

    public const PROCESSING = 'processing';

    public const PAID = 'paid';

    public const OPEN = 'open';

    public const NOTHING = 'nothing';

    public const FUEL = 'fuel';

    public const ALLOWANCE = 'allowance';

    public const MAINTENANCE = 'maintenance';

    public const WAGES = 'wages';

    public const COST_KINDS = [self::FUEL, self::ALLOWANCE, self::WAGES, self::MAINTENANCE];

    public function __construct(private readonly WalletService $wallet) {}

    /** @return list<string> */
    public function ownerIds(): array
    {
        return array_map(strval(...), array_keys($this->fleetByOwner()->all()));
    }

    /** @return list<array<string, mixed>> */
    public function owed(): array
    {
        $calendar = $this->calendar();
        $lastClosedDay = now()->subDay()->startOfDay();
        $lines = [];

        foreach ($this->fleetByOwner() as $trucks) {
            $owner = $trucks->first()?->ownerPartner;

            if ($owner === null) {
                continue;
            }

            $earliest = $this->earliestUnsettled($owner, $trucks);

            if ($earliest === null) {
                continue;
            }

            foreach ($this->periodsFor($owner, $calendar, $earliest, $lastClosedDay) as $period) {
                if ($period->end->gt($lastClosedDay)) {
                    continue;
                }

                $cutoff = $this->cutoff($owner, $trucks, $period, $calendar, summarizeByTruck: true);

                if (in_array($cutoff['state'], [self::PAID, self::NOTHING, self::OPEN], true)) {
                    continue;
                }

                $lines[] = $this->line($owner, $trucks, $cutoff);
            }
        }

        return $lines;
    }

    /** @return array{by_truck: array<string, int>, payments: list<array<string, mixed>>} */
    public function paymentSummary(PayPeriod $period, bool $includePayments): array
    {
        if (! $includePayments && $period->end->gte(now()->startOfDay())) {
            return ['by_truck' => [], 'payments' => []];
        }

        $calendar = $this->calendar();
        $amounts = [];
        $payments = [];

        foreach ($this->fleetByOwner() as $trucks) {
            $owner = $trucks->first()?->ownerPartner;
            if ($owner === null) {
                continue;
            }

            $cutoff = $this->cutoff($owner, $trucks, $period, $calendar, summarizeByTruck: true);
            $amounts += $cutoff['net_by_vehicle'];
            if ($includePayments && ($cutoff['runs_count'] > 0 || $cutoff['costs_cents'] > 0 || $cutoff['settlement'] !== null)) {
                $payments[] = [
                    'id' => $owner->getKey(),
                    'name' => $owner->name,
                    'plates' => $trucks->pluck('plate')->implode(', '),
                    'truck_scope' => $this->truckScope($trucks),
                    'due_on' => $cutoff['due_on'],
                    'state' => $cutoff['state'],
                    'net_cents' => $cutoff['net_cents'],
                    'settlement' => $cutoff['settlement'],
                ];
            }
        }

        return ['by_truck' => $amounts, 'payments' => collect($payments)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all()];
    }

    /** @return array<string, mixed> */
    public function statement(Carbon $from, Carbon $to, ?string $truckerId = null): array
    {
        $calendar = $this->calendar();
        $periods = $calendar->between($from, $to);

        $owners = $this->fleetByOwner($truckerId)
            ->map(function (Collection $trucks) use ($from, $to, $calendar): ?array {
                $owner = $trucks->first()?->ownerPartner;

                if ($owner === null) {
                    return null;
                }

                $ownerPeriods = $this->periodsFor($owner, $calendar, $from, $to);
                $cutoffs = array_map(fn (PayPeriod $period): array => $this->cutoff($owner, $trucks, $period, $calendar), $ownerPeriods);
                $unpaid = array_filter($cutoffs, static fn (array $cutoff): bool => $cutoff['state'] === self::UNPAID);
                $sum = static fn (string $key): int => (int) array_sum(array_column($cutoffs, $key));

                return [
                    'id' => $owner->getKey(),
                    'name' => $owner->name,
                    'business_name' => $owner->business_name,
                    'phone' => $owner->phone,
                    'trip_ticket_email' => $owner->trip_ticket_email,
                    'trip_ticket_cc_email' => $owner->trip_ticket_cc_email,
                    'billing_email' => $owner->billing_email,
                    'billing_cc_email' => $owner->billing_cc_email,
                    'plates' => $trucks->pluck('plate')->values()->all(),
                    'trucks' => $trucks->map(static fn (Vehicle $vehicle): array => [
                        'id' => $vehicle->getKey(),
                        'plate' => $vehicle->plate,
                        'arrangement' => $vehicle->terms()->value,
                        'arrangement_label' => $vehicle->terms()->label(),
                        'fleet_keeps_bp' => $vehicle->shareRateBp(),
                        'owner_keeps_bp' => 10_000 - $vehicle->shareRateBp(),
                    ])->values()->all(),
                    'cutoffs' => array_reverse($cutoffs),
                    'totals' => [
                        'runs' => $sum('runs_count'),
                        'gross_cents' => $sum('gross_cents'),
                        'commission_cents' => $sum('commission_cents'),
                        'share_cents' => $sum('share_cents'),
                        'fuel_cents' => $sum('fuel_cents'),
                        'allowance_cents' => $sum('allowance_cents'),
                        'wages_cents' => $sum('wages_cents'),
                        'maintenance_cents' => $sum('maintenance_cents'),
                        'costs_cents' => $sum('costs_cents'),
                        'net_cents' => $sum('net_cents'),
                        'unpaid_cents' => array_sum(array_map(static fn (array $cutoff): int => max(0, $cutoff['net_cents']), $unpaid)),
                    ],
                ];
            })
            ->filter()
            ->sortBy('name')
            ->values()
            ->all();

        return [
            'from' => $periods === [] ? $from->toDateString() : $periods[0]->start->toDateString(),
            'to' => $periods === [] ? $to->toDateString() : end($periods)->end->toDateString(),
            'calendar' => 'Owner billing cutoffs run from the 26th to the 5th, the 6th to the 15th, and the 16th to the 25th. Subcontracted payables and the Owners app start with December 6–15, 2026. Billing is 25 calendar days after cutoff.',
            'owners' => $owners,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function history(Trucker $owner, int $limit = 100): array
    {
        $settlements = WalletEntry::query()
            ->where('trucker_id', $owner->getKey())
            ->whereIn('kind', [
                WalletEntryKind::Payout->value,
                WalletEntryKind::Remittance->value,
                WalletEntryKind::Adjustment->value,
            ])
            ->withCount(['settles as runs_count' => static fn ($query) => $query
                ->where('kind', WalletEntryKind::Earning->value)])
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return $settlements
            ->map(static function (WalletEntry $entry): array {
                $period = $entry->coversCutoff()
                    ? PayPeriod::formatRange($entry->period_start, $entry->period_end)
                    : null;

                return [
                    'id' => $entry->getKey(),
                    'kind' => $entry->kind->value,
                    'kind_label' => $entry->kind->label(),
                    'description' => $entry->describe(),
                    'amount_cents' => (int) $entry->amount_cents,
                    'status' => $entry->status->value,
                    'state' => $entry->kind === WalletEntryKind::Adjustment
                        ? ($entry->amount_cents < 0 ? 'charged' : 'credited')
                        : ($entry->isInFlight() ? self::PROCESSING : self::PAID),
                    'method' => $entry->method,
                    'reference' => $entry->reference,
                    'note' => $entry->note,
                    'occurred_on' => $entry->occurred_on?->toDateString(),
                    'period_start' => $entry->period_start?->toDateString(),
                    'period_end' => $entry->period_end?->toDateString(),
                    'period_label' => $period,
                    'runs_count' => (int) $entry->runs_count,
                ];
            })
            ->values()
            ->all();
    }

    public function settle(
        Trucker $owner,
        Carbon $start,
        Carbon $end,
        ?string $reference = null,
        ?string $note = null,
        ?int $recordedBy = null,
        ?CarbonInterface $occurredOn = null,
        string $method = WalletService::DEFAULT_METHOD,
        bool $cleared = false,
        ?string $fundingSource = null,
        ?string $subcategory = null,
    ): WalletEntry {
        $calendar = $this->calendar();
        $period = $calendar->matching($start, $end);

        abort_if($period === null, 422, 'Choose an owner billing cutoff from Payables.');
        abort_if($period->end->gte(now()->startOfDay()), 422, "The {$period->label()} cutoff has not closed yet.");

        $trucks = $this->fleetByOwner()->get($owner->getKey());

        abort_if($trucks === null, 422, "{$owner->name} does not own a rented or sub-contracted truck.");

        $cutoff = $this->cutoff($owner, $trucks, $period, $calendar);

        abort_if(
            in_array($cutoff['state'], [self::PAID, self::PROCESSING], true),
            422,
            "The {$period->label()} cutoff has already been settled for {$owner->name}.",
        );

        $entryIds = array_values(array_map(
            static fn (array $run): string => $run['id'],
            array_filter($cutoff['runs'], static fn (array $run): bool => $run['state'] === self::UNPAID),
        ));

        return $this->wallet->payOutCutoff(
            trucker: $owner,
            entryIds: $entryIds,
            costsCents: $cutoff['costs_cents'],
            costsNote: $this->costsNote($cutoff),
            periodStart: $period->start,
            periodEnd: $period->end,
            periodLabel: $period->label(),
            reference: $reference,
            note: $note,
            recordedBy: $recordedBy,
            occurredOn: $occurredOn,
            method: $method,
            cleared: $cleared,
            fundingSource: $fundingSource,
            subcategory: $subcategory,
        );
    }

    /**
     * @param  Collection<int, Vehicle>  $trucks
     * @return array<string, mixed>
     */
    private function cutoff(Trucker $owner, Collection $trucks, PayPeriod $period, PayrollCalendar $calendar, bool $summarizeByTruck = false): array
    {
        $start = $period->start->toDateString();
        $end = $period->end->toDateString();
        $vehicleIds = $trucks->modelKeys();
        $plates = $trucks->pluck('plate', 'id');

        $marker = WalletEntry::query()
            ->forCutoff($owner->getKey(), $start, $end)
            ->whereIn('kind', [WalletEntryKind::Payout->value, WalletEntryKind::Adjustment->value])
            ->get();

        $payout = $marker->first(static fn (WalletEntry $entry): bool => $entry->kind === WalletEntryKind::Payout);
        $deduction = $marker->first(static fn (WalletEntry $entry): bool => $entry->kind === WalletEntryKind::Adjustment);
        $markerIds = $marker->modelKeys();
        $settledDays = $this->previouslyChargedDays($owner, $start, $end, $marker->min('id'));

        $runs = WalletEntry::query()
            ->where('trucker_id', $owner->getKey())
            ->where('kind', WalletEntryKind::Earning->value)
            ->whereNotNull('trip_id')
            ->whereHas('trip', static fn ($trip) => $trip->withTrashed()->whereIn('vehicle_id', $vehicleIds))
            ->whereDate('occurred_on', '>=', $start)
            ->whereDate('occurred_on', '<=', $end)
            ->with([
                'trip' => static fn ($trip) => $trip->withTrashed()
                    ->select(['id', 'reference', 'origin', 'destination', 'trip_type', 'vehicle_id', 'price_cents', 'customer_id', 'driver_id', 'pricing_zone_id'])
                    ->with($summarizeByTruck ? ['customer:id,name,vat_treatment'] : [
                        'customer:id,name,vat_treatment', 'driver:id,name', 'helpers:drivers.id,drivers.name', 'pricingZone:id,code',
                        'deliveryLog:id,trip_id,fuel_paid_by_owner',
                    ]),
                'settlement:id,kind,status,reference,occurred_on',
            ])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->map(static function (WalletEntry $entry) use ($plates, $markerIds, $summarizeByTruck): array {
                $onThisCutoff = $entry->settled_by !== null && in_array($entry->settled_by, $markerIds, true);
                $price = (int) ($entry->trip?->price_cents ?? 0);
                $base = (int) $entry->gross_cents;
                $share = (int) $entry->amount_cents;

                return [
                    'id' => $entry->getKey(),
                    'trip_id' => $entry->trip_id,
                    'reference' => $entry->trip?->reference,
                    'on' => $entry->occurred_on?->toDateString(),
                    'origin' => $entry->trip?->origin,
                    'destination' => $entry->trip?->destination,
                    'customer' => $entry->trip?->customer?->name,
                    ...($summarizeByTruck ? ['vehicle_id' => $entry->trip?->vehicle_id] : []),
                    'plate' => $plates[$entry->trip?->vehicle_id] ?? null,
                    ...($summarizeByTruck ? [] : [
                        'trip_type' => $entry->trip?->trip_type,
                        'zone' => $entry->trip?->trip_type === 'stock_transfer' ? null : $entry->trip?->pricingZone?->code,
                        'driver' => $entry->trip?->driver?->name,
                        'helpers' => $entry->trip?->helpers->pluck('name')->all() ?? [],
                        'fuel_paid_by_owner' => (bool) $entry->trip?->deliveryLog?->fuel_paid_by_owner,
                    ]),
                    'price_cents' => $price,
                    'vat_treatment_label' => $entry->trip?->customer?->vatTreatment()->label(),
                    'vat_in_price_cents' => max(0, $price - $base),
                    'gross_cents' => $base,
                    'fleet_keeps_bp' => (int) $entry->rate_bp,
                    'commission_cents' => $base - $share,
                    'share_cents' => $share,
                    'state' => $entry->paymentState() ?? self::UNPAID,
                    'counted' => ($markerIds === [] && $entry->settled_by === null) || $onThisCutoff,
                    'paid_elsewhere' => $entry->settled_by !== null && ! $onThisCutoff
                        ? $entry->settlement?->reference ?? $entry->settlement?->occurred_on?->toDateString()
                        : null,
                ];
            })
            ->values();

        $financeTrucks = Truck::query()
            ->whereIn('vehicle_id', $vehicleIds)
            ->get(['id', 'vehicle_id', 'plate']);
        $trucksByFinanceId = $financeTrucks
            ->mapWithKeys(static fn (Truck $truck): array => [$truck->getKey() => $plates[$truck->vehicle_id] ?? $truck->plate]);

        $ledger = $trucksByFinanceId->isEmpty()
            ? collect()
            : LedgerEntry::query()
                ->whereIn('truck_id', $trucksByFinanceId->keys()->all())
                ->whereDate('date', '>=', $start)
                ->whereDate('date', '<=', $end)
                ->where(static fn ($query) => $query
                    ->where('fuel_cents', '>', 0)
                    ->orWhere('allowance_cents', '>', 0)
                    ->orWhere('driver_salary_cents', '>', 0)
                    ->orWhere('helper_salary_cents', '>', 0)
                    ->orWhere('maintenance_cents', '>', 0))
                ->get(['id', 'truck_id', 'date', 'fuel_cents', 'allowance_cents', 'driver_salary_cents', 'helper_salary_cents', 'maintenance_cents'])
                ->reject(static fn (LedgerEntry $row): bool => isset($settledDays[$row->date->toDateString()]));

        $onSheet = [
            self::FUEL => (int) $ledger->sum('fuel_cents'),
            self::ALLOWANCE => (int) $ledger->sum('allowance_cents'),
            self::WAGES => (int) $ledger->sum(self::wages(...)),
            self::MAINTENANCE => (int) $ledger->sum('maintenance_cents'),
        ];

        $costs = $summarizeByTruck || $trucksByFinanceId->isEmpty()
            ? collect()
            : $this->costSources($trucks, $trucksByFinanceId, $ledger, $start, $end, $settledDays);

        $counted = $runs->where('counted', true);
        $gross = (int) $counted->sum('gross_cents');
        $share = (int) $counted->sum('share_cents');
        $paidElsewhere = (int) $runs->whereNotNull('paid_elsewhere')->sum('share_cents');
        $costsCents = $deduction === null ? array_sum($onSheet) : abs((int) $deduction->amount_cents);
        $net = $share - $costsCents;

        $state = match (true) {
            $payout !== null => $payout->isInFlight() ? self::PROCESSING : self::PAID,
            $deduction !== null => self::PAID,
            $period->end->gte(now()->startOfDay()) => self::OPEN,
            $share === 0 && $costsCents === 0 => self::NOTHING,
            default => self::UNPAID,
        };

        $settlement = $payout ?? $deduction;
        $netByVehicle = [];
        if ($summarizeByTruck && $state === self::UNPAID && $net > 0) {
            $vehicleByFinanceId = $financeTrucks->pluck('vehicle_id', 'id');
            $netByVehicle = $counted->groupBy('vehicle_id')->map->sum('share_cents')->all();
            foreach ($ledger as $entry) {
                $vehicleId = $vehicleByFinanceId[$entry->truck_id];
                $netByVehicle[$vehicleId] = ($netByVehicle[$vehicleId] ?? 0)
                    - $entry->fuel_cents - $entry->allowance_cents - self::wages($entry) - $entry->maintenance_cents;
            }
        }

        return [
            'start' => $start,
            'end' => $end,
            'label' => $period->label(),
            'short' => $period->short(),
            'due_on' => $calendar->releaseFor($period->end)->toDateString(),
            'state' => $state,
            'runs' => $runs->all(),
            'runs_count' => $counted->count(),
            'costs' => $costs->all(),
            'gross_cents' => $gross,
            'commission_cents' => $gross - $share,
            'share_cents' => $share,
            'paid_elsewhere_cents' => $paidElsewhere,
            'fuel_cents' => $onSheet[self::FUEL],
            'allowance_cents' => $onSheet[self::ALLOWANCE],
            'wages_cents' => $onSheet[self::WAGES],
            'maintenance_cents' => $onSheet[self::MAINTENANCE],
            'costs_cents' => $costsCents,
            'net_cents' => $net,
            ...($summarizeByTruck ? ['net_by_vehicle' => $netByVehicle] : []),
            'settlement' => $settlement === null ? null : [
                'id' => $settlement->getKey(),
                'kind' => $settlement->kind->value,
                'amount_cents' => abs((int) $settlement->amount_cents),
                'reference' => $settlement->reference,
                'method' => $settlement->method,
                'occurred_on' => $settlement->occurred_on?->toDateString(),
                'status' => $settlement->status->value,
            ],
        ];
    }

    /**
     * @param  Collection<int, Vehicle>  $trucks
     * @param  Collection<string, string|null>  $trucksByFinanceId
     * @param  Collection<int, LedgerEntry>  $ledger
     * @return Collection<int, array<string, mixed>>
     */
    private function costSources(Collection $trucks, Collection $trucksByFinanceId, Collection $ledger, string $start, string $end, array $settledDays): Collection
    {
        $truckIds = $trucksByFinanceId->keys()->all();
        $plates = $trucks->pluck('plate', 'id');

        $fills = FuelRecord::query()
            ->whereIn('posted_truck_id', $truckIds)
            ->where('posted_cents', '>', 0)
            ->whereDate('posted_on', '>=', $start)
            ->whereDate('posted_on', '<=', $end)
            ->with(['driver:id,name', 'paymentSource:id,name,last_four'])
            ->orderBy('posted_on')
            ->get()
            ->map(static fn (FuelRecord $fill): array => [
                'kind' => self::FUEL,
                'source' => 'fill',
                'on' => $fill->posted_on?->toDateString(),
                'plate' => $trucksByFinanceId[$fill->posted_truck_id] ?? null,
                'label' => $fill->receipt_no === null ? 'Fuel fill' : "Fill · {$fill->receipt_no}",
                'detail' => $fill->driver?->name,
                'litres' => $fill->litres === null ? null : (float) $fill->litres,
                'paid_with' => $fill->paymentSource?->label(),
                'cents' => (int) $fill->posted_cents,
            ]);

        $logs = DeliveryLog::query()
            ->whereIn('posted_truck_id', $truckIds)
            ->where(static fn ($query) => $query
                ->where('posted_fuel_cents', '>', 0)
                ->orWhere('posted_driver_allowance_cents', '>', 0)
                ->orWhere('posted_helper_allowance_cents', '>', 0)
                ->orWhere('posted_allowance_cents', '>', 0)
                ->orWhere('posted_driver_salary_cents', '>', 0)
                ->orWhere('posted_helper_salary_cents', '>', 0))
            ->whereDate('posted_on', '>=', $start)
            ->whereDate('posted_on', '<=', $end)
            ->with([
                'trip' => static fn ($trip) => $trip->withTrashed()->select(['id', 'reference', 'origin', 'destination']),
                'paymentSource:id,name,last_four',
                'fuelEntries' => static fn ($entries) => $entries->where('kind', DeliveryFuelEntry::EXPENSE)
                    ->select(['id', 'delivery_log_id', 'litres']),
            ])
            ->orderBy('posted_on')
            ->get();

        $onRuns = $logs
            ->filter(static fn (DeliveryLog $log): bool => (int) $log->posted_fuel_cents > 0)
            ->map(static fn (DeliveryLog $log): array => [
                'kind' => self::FUEL,
                'source' => 'run',
                'on' => $log->posted_on?->toDateString(),
                'plate' => $trucksByFinanceId[$log->posted_truck_id] ?? null,
                'label' => $log->trip?->reference === null ? 'Fuel on a run' : "Run {$log->trip->reference}",
                'detail' => $log->trip === null ? null : "{$log->trip->origin} → {$log->trip->destination}",
                'trip_id' => $log->trip_id,
                'litres' => $log->fuelEntries->isEmpty() ? $log->fuel_litres
                    : ($log->fuelEntries->whereNotNull('litres')->isEmpty() ? null : (float) $log->fuelEntries->sum('litres')),
                'paid_with' => $log->paymentSource?->label(),
                'cents' => (int) $log->posted_fuel_cents,
            ]);

        $runCosts = $logs
            ->flatMap(static function (DeliveryLog $log) use ($trucksByFinanceId): array {
                $run = $log->trip?->reference === null ? 'a run' : "run {$log->trip->reference}";
                $route = $log->trip === null ? null : "{$log->trip->origin} → {$log->trip->destination}";
                $rows = [];

                foreach ([
                    [self::ALLOWANCE, 'Driver allowance', (int) $log->posted_driver_allowance_cents],
                    [self::ALLOWANCE, 'Helper allowance', (int) $log->posted_helper_allowance_cents],
                    [self::ALLOWANCE, 'Allowance', (int) $log->posted_allowance_cents],
                    [self::WAGES, 'Driver salary', (int) $log->posted_driver_salary_cents],
                    [self::WAGES, 'Helper salary', (int) $log->posted_helper_salary_cents],
                ] as [$kind, $who, $cents]) {
                    if ($cents > 0) {
                        $rows[] = [
                            'kind' => $kind,
                            'trip_id' => $log->trip_id,
                            'seat' => $kind === self::WAGES ? ($who === 'Driver salary' ? 'driver' : 'helper') : null,
                            'source' => 'run',
                            'on' => $log->posted_on?->toDateString(),
                            'plate' => $trucksByFinanceId[$log->posted_truck_id] ?? null,
                            'label' => "{$who} · {$run}",
                            'detail' => $route,
                            'litres' => null,
                            'paid_with' => null,
                            'cents' => $cents,
                        ];
                    }
                }

                return $rows;
            });

        $jobs = MaintenanceJob::query()
            ->whereIn('vehicle_id', $trucks->modelKeys())
            ->where('posted_cents', '>', 0)
            ->whereDate('completed_on', '>=', $start)
            ->whereDate('completed_on', '<=', $end)
            ->with('supplier:id,name')
            ->orderBy('completed_on')
            ->get()
            ->map(static fn (MaintenanceJob $job): array => [
                'kind' => self::MAINTENANCE,
                'source' => 'job',
                'on' => $job->completed_on?->toDateString(),
                'plate' => $plates[$job->vehicle_id] ?? null,
                'label' => $job->kind,
                'detail' => trim(implode(' · ', array_filter([$job->supplier?->name, $job->reference]))) ?: null,
                'litres' => null,
                'paid_with' => null,
                'cents' => (int) $job->posted_cents,
            ]);

        $sources = $fills->concat($onRuns)->concat($runCosts)->concat($jobs)
            ->reject(static fn (array $row): bool => isset($settledDays[$row['on']]))->sortBy('on')->values();

        $labels = [
            self::FUEL => ['Fuel entered on the truck sheet', 'Typed straight into the ledger, not from a fill or a run'],
            self::ALLOWANCE => ['Allowance entered on the truck sheet', 'Typed straight into the ledger, not from a run'],
            self::WAGES => ['Wages entered on the truck sheet', 'Driver and helper wages without a linked run'],
            self::MAINTENANCE => ['Maintenance entered on the truck sheet', 'Typed straight into the ledger, not from a service job'],
        ];

        $remainders = collect();

        foreach (self::COST_KINDS as $kind) {
            $explained = $sources
                ->where('kind', $kind)
                ->groupBy('plate')
                ->map(static fn (Collection $rows): int => (int) $rows->sum('cents'));

            $ledger
                ->groupBy(static fn (LedgerEntry $row): string => (string) ($trucksByFinanceId[$row->truck_id] ?? ''))
                ->map(static fn (Collection $rows): int => (int) $rows->sum($kind === self::WAGES ? self::wages(...) : "{$kind}_cents"))
                ->map(static fn (int $total, string $plate): int => $total - (int) ($explained[$plate] ?? 0))
                ->filter(static fn (int $left): bool => $left > 0)
                ->each(static function (int $left, string $plate) use (&$remainders, $kind, $labels): void {
                    $remainders->push([
                        'kind' => $kind,
                        'source' => 'ledger',
                        'on' => null,
                        'plate' => $plate === '' ? null : $plate,
                        'label' => $labels[$kind][0],
                        'detail' => $labels[$kind][1],
                        'litres' => null,
                        'paid_with' => null,
                        'cents' => $left,
                    ]);
                });
        }

        return $sources->concat($remainders)->values();
    }

    /** @param array<string, mixed> $cutoff */
    private function costsNote(array $cutoff): string
    {
        $parts = [];

        foreach (self::COST_KINDS as $kind) {
            if ($cutoff["{$kind}_cents"] > 0) {
                $word = $kind === self::ALLOWANCE ? 'allowances' : $kind;
                $parts[] = "{$word} {$this->peso($cutoff["{$kind}_cents"])}";
            }
        }

        return ucfirst(implode(', ', $parts))." on {$cutoff['label']}";
    }

    /**
     * @param  Collection<int, Vehicle>  $trucks
     * @param  array<string, mixed>  $cutoff
     * @return array<string, mixed>
     */
    private function line(Trucker $owner, Collection $trucks, array $cutoff): array
    {
        $processing = $cutoff['state'] === self::PROCESSING;
        $sent = $processing ? (int) $cutoff['settlement']['amount_cents'] : 0;
        $runs = (int) $cutoff['runs_count'];
        $breakdown = [];
        foreach ($trucks as $truck) {
            $net = $cutoff['net_by_vehicle'][$truck->getKey()] ?? 0;
            if ($net !== 0) {
                $breakdown[] = ['vehicle_id' => $truck->getKey(), 'plate' => $truck->plate, 'net_cents' => (int) $net];
            }
        }

        $detail = sprintf(
            '%s · %s · %d %s %s',
            $breakdown ? implode(', ', array_column($breakdown, 'plate')) : $trucks->pluck('plate')->implode(', '),
            $cutoff['label'],
            $runs,
            $runs === 1 ? 'run' : 'runs',
            $this->peso($cutoff['share_cents']),
        );

        foreach (self::COST_KINDS as $kind) {
            if ($cutoff["{$kind}_cents"] > 0) {
                $detail .= " − {$kind} {$this->peso($cutoff["{$kind}_cents"])}";
            }
        }

        if ($cutoff['net_cents'] < 0) {
            $detail .= ' · costs exceed the share by '.$this->peso(-$cutoff['net_cents']);
        }

        return [
            'id' => "{$owner->getKey()}:{$cutoff['start']}:{$cutoff['end']}",
            'trucker_id' => $owner->getKey(),
            'period_start' => $cutoff['start'],
            'period_end' => $cutoff['end'],
            'period_label' => $cutoff['label'],
            'truck_breakdown' => $breakdown,
            'name' => $owner->name,
            'detail' => $detail,
            'truck_scope' => $this->truckScope($trucks),
            'amount_cents' => $processing ? $sent : max(0, (int) $cutoff['net_cents']),
            'in_flight_cents' => $sent,
            'due_on' => $cutoff['due_on'],
            'settle_at' => self::SETTLE_AT,
        ];
    }

    /** @param Collection<int, Vehicle> $trucks */
    private function truckScope(Collection $trucks): string
    {
        $types = $trucks->map(fn (Vehicle $vehicle): VehicleArrangement => $vehicle->terms())->uniqueStrict();

        return $types->count() > 1 ? 'mixed' : $types->first()->value;
    }

    /** @return Collection<string, Collection<int, Vehicle>> */
    private function fleetByOwner(?string $truckerId = null): Collection
    {
        return Vehicle::query()
            ->withTrashed()
            ->with('ownerPartner')
            ->whereNotNull('owner_trucker_id')
            ->when($truckerId !== null, static fn (Builder $query) => $query->where('owner_trucker_id', $truckerId))
            ->orderBy('plate')
            ->get()
            ->filter(static fn (Vehicle $vehicle): bool => $vehicle->sharesRevenue())
            ->groupBy('owner_trucker_id')
            ->toBase();
    }

    /** @param Collection<int, Vehicle> $trucks */
    private function earliestUnsettled(Trucker $owner, Collection $trucks): ?Carbon
    {
        $vehicleIds = $trucks->modelKeys();

        $first = WalletEntry::query()
            ->where('trucker_id', $owner->getKey())
            ->where('kind', WalletEntryKind::Earning->value)
            ->landed()
            ->whereNull('settled_by')
            ->whereNotNull('trip_id')
            ->whereHas('trip', static fn ($trip) => $trip->withTrashed()->whereIn('vehicle_id', $vehicleIds))
            ->min('occurred_on');

        $onItsWay = WalletEntry::query()
            ->where('trucker_id', $owner->getKey())
            ->where('kind', WalletEntryKind::Payout->value)
            ->inFlight()
            ->whereNotNull('period_start')
            ->min('period_start');

        $dates = array_filter([$first, $onItsWay]);

        return $dates === [] ? null : Carbon::parse((string) min($dates));
    }

    /** @return list<PayPeriod> */
    private function periodsFor(Trucker $owner, PayrollCalendar $calendar, Carbon $from, Carbon $to): array
    {
        $periods = collect($calendar->between($from, $to));
        $settled = $this->overlappingSettlements($owner, $from->toDateString(), $to->toDateString())
            ->whereIn('kind', [WalletEntryKind::Payout->value, WalletEntryKind::Adjustment->value])
            ->get(['period_start', 'period_end']);

        foreach ($settled as $entry) {
            $periods->push(PayPeriod::between($entry->period_start, $entry->period_end, 0, 3));
        }

        return $periods->unique(fn (PayPeriod $period): string => $period->start->toDateString().'|'.$period->end->toDateString())
            ->sortBy(fn (PayPeriod $period): string => $period->end->toDateString())->values()->all();
    }

    /** @return array<string, true> */
    private function previouslyChargedDays(Trucker $owner, string $start, string $end, ?string $before): array
    {
        $charged = $this->overlappingSettlements($owner, $start, $end)
            ->whereIn('kind', [WalletEntryKind::Payout->value, WalletEntryKind::Adjustment->value])
            ->when($before !== null, fn (Builder $query) => $query->where('id', '<', $before))
            ->get(['period_start', 'period_end']);
        $days = [];

        foreach ($charged as $entry) {
            $first = max($start, $entry->period_start->toDateString());
            $last = min($end, $entry->period_end->toDateString());
            for ($day = Carbon::parse($first); $day->toDateString() <= $last; $day->addDay()) {
                $days[$day->toDateString()] = true;
            }
        }

        return $days;
    }

    private function overlappingSettlements(Trucker $owner, string $start, string $end): Builder
    {
        return WalletEntry::query()->where('trucker_id', $owner->getKey())
            ->whereDate('period_start', '<=', $end)->whereDate('period_end', '>=', $start);
    }

    private static function wages(LedgerEntry $row): int
    {
        return $row->driver_salary_cents + $row->helper_salary_cents;
    }

    public function calendar(): PayrollCalendar
    {
        return PayrollCalendar::of([5, 15, 25], 25);
    }

    private function peso(int $cents): string
    {
        return '₱'.number_format($cents / 100, 2);
    }
}
