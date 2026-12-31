<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\Truck;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Trucker\Services\WalletService;
use App\Domain\Vehicle\Models\MaintenanceJob;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\Services\TruckRentService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PayablesService
{
    public function __construct(
        private readonly WalletService $wallet,
        private readonly PayrollCostService $payroll,
        private readonly OwnerPayablesService $owners,
        private readonly Tenant $tenant,
    ) {}

    /** @return array<string, mixed> */
    public function overview(bool $includePayrollDrafts = false, ?CarbonInterface $businessTime = null): array
    {
        $businessTime ??= now();
        $groups = [
            $this->truckers(),
            $this->truckOwners(),
            $this->rentedTrucks(),
            $this->supplierBills($businessTime),
            $this->payrollOwed($businessTime),
            $this->otherSpend(),
        ];

        return [
            'total_cents' => array_sum(array_column($groups, 'total_cents')),
            'in_flight_cents' => array_sum(array_column($groups, 'in_flight_cents')),
            'groups' => $groups,
            ...($includePayrollDrafts ? ['payroll_drafts' => $this->payrollDrafts()] : []),
        ];
    }

    public function truckCutoff(?string $date, string $basis = 'payroll'): array
    {
        $ownerBilling = $basis !== 'payroll';
        $minimum = $basis === 'subcontracted' ? OwnerPayablesService::FIRST_PORTAL_CUTOFF : null;
        $calendar = $ownerBilling ? $this->owners->calendar() : PayrollCalendar::for($this->tenant->company());
        $billingDay = $ownerBilling
            ? Carbon::parse(now(BillingCutoff::TIMEZONE)->toDateString())->subDays($calendar->releaseLagDays)->addDay()
            : null;
        $period = $date === null
            ? $calendar->justClosed($billingDay)
            : $calendar->between(Carbon::parse($date), Carbon::parse($date))[0];
        if ($minimum !== null && $period->start->toDateString() < $minimum) {
            $first = Carbon::parse($minimum);
            $period = $calendar->between($first, $first)[0];
        }
        $start = $period->start->toDateString();
        $end = $period->end->toDateString();
        $today = now();

        $ownerSummary = $this->owners->paymentSummary($period, $ownerBilling);
        $balances = collect($ownerSummary['by_truck'])
            ->map(fn (int $amount, string $id): array => ['vehicle_id' => $id, 'truck_id' => null, 'kind' => 'owner', 'cents' => $amount])
            ->values();
        $expenses = Expense::query()->where('status', StatusValue::Pending->value)
            ->whereHas('category')
            ->where(fn (Builder $query) => $query->whereNotNull('vehicle_id')->orWhereNotNull('truck_id')->orWhereNotNull('trip_id'))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $ordinary) => $ordinary->whereNull('scheduled_due_on')
                    ->whereDate('date', '>=', $start)->whereDate('date', '<=', $end))
                ->orWhere(fn (Builder $scheduled) => $scheduled
                    ->whereDate('scheduled_due_on', '>=', $start)->whereDate('scheduled_due_on', '<=', $end)))
            ->with(['trip' => fn ($trip) => $trip->withTrashed()->select('id', 'vehicle_id')])
            ->get();
        foreach ($expenses as $expense) {
            $balances->push([
                'vehicle_id' => $expense->vehicle_id ?? $expense->trip?->vehicle_id,
                'truck_id' => $expense->truck_id,
                'kind' => 'expense',
                'cents' => (int) $expense->amount_cents,
            ]);
        }

        $bills = $this->billsOwedAsOf($today, $start, $end);
        $jobsByBill = MaintenanceJob::query()->whereIn('invoice_id', $bills->pluck('invoice.id')->all())
            ->get(['invoice_id', 'vehicle_id'])->groupBy('invoice_id');
        foreach ($bills as $bill) {
            $invoice = $bill['invoice'];
            $vehicles = ($jobsByBill->get($invoice->id) ?? collect())->pluck('vehicle_id')
                ->push($invoice->trip?->vehicle_id)->filter()->unique()->values();
            if ($vehicles->count() === 1) {
                $balances->push(['vehicle_id' => $vehicles[0], 'truck_id' => null, 'kind' => 'supplier', 'cents' => $bill['owed_cents']]);
            }
        }

        $trucks = Truck::query()->whereKey($balances->pluck('truck_id')->filter()->unique()->all())->get()->keyBy('id');
        $vehicleIds = $balances->pluck('vehicle_id')->concat($trucks->pluck('vehicle_id'))->filter()->unique()->all();
        $vehicles = Vehicle::withTrashed()->whereKey($vehicleIds)->get(['id', 'plate', 'model', 'arrangement'])->keyBy('id');
        $rows = $balances->groupBy(function (array $line) use ($trucks): string {
            $vehicleId = $line['vehicle_id'] ?? $trucks->get($line['truck_id'])?->vehicle_id;

            return $vehicleId !== null ? 'vehicle:'.$vehicleId : 'truck:'.($line['truck_id'] ?? '');
        })->map(function (Collection $lines, string $key) use ($vehicles, $trucks): ?array {
            [$type, $id] = explode(':', $key, 2);
            $vehicle = $type === 'vehicle' ? $vehicles->get($id) : null;
            $truck = $type === 'truck' ? $trucks->get($id) : null;
            $total = (int) $lines->sum('cents');
            if (($vehicle === null && $truck === null) || $lines->every(fn (array $line): bool => $line['cents'] === 0)) {
                return null;
            }

            return [
                'id' => $key,
                'plate' => $vehicle?->plate ?? $truck?->plate,
                'label' => $vehicle?->model ?? $truck?->label,
                'arrangement' => $vehicle?->terms()->value,
                'owner_cents' => (int) $lines->where('kind', 'owner')->sum('cents'),
                'expense_cents' => (int) $lines->where('kind', 'expense')->sum('cents'),
                'supplier_cents' => (int) $lines->where('kind', 'supplier')->sum('cents'),
                'total_cents' => $total,
            ];
        })->filter()->sortBy('plate', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return [
            'start' => $start,
            'end' => $end,
            'label' => $period->label(),
            'billing_on' => $ownerBilling ? $calendar->releaseFor($period->end)->toDateString() : null,
            'minimum' => $minimum,
            'previous' => $start === $minimum ? null : $period->start->copy()->subDay()->toDateString(),
            'next' => $period->end->copy()->addDay()->toDateString(),
            'open' => $period->end->gte($today->copy()->startOfDay()),
            'trucks' => $rows->all(),
            'owner_payments' => $ownerSummary['payments'],
            'total_cents' => (int) $rows->sum('total_cents'),
        ];
    }

    public function subcontractorRates(): array
    {
        return Vehicle::query()->where('arrangement', VehicleArrangement::SubContracted->value)
            ->whereNotNull('owner_trucker_id')
            ->with('ownerPartner:id,name,business_name,phone')
            ->orderBy('plate')->get()
            ->map(fn (Vehicle $vehicle): array => $this->subcontractorRate($vehicle))->all();
    }

    public function updateSubcontractorRate(Vehicle $vehicle, int $basisPoints): array
    {
        return DB::transaction(function () use ($vehicle, $basisPoints): array {
            $truck = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->getKey());
            abort_unless($truck->terms() === VehicleArrangement::SubContracted && $truck->owner_trucker_id !== null,
                422, 'Only a subcontracted truck with an assigned owner can have its rate changed here.');

            $truck->update(['share_bp' => $basisPoints]);

            return $this->subcontractorRate($truck);
        });
    }

    private function subcontractorRate(Vehicle $vehicle): array
    {
        return [
            'id' => $vehicle->getKey(),
            'plate' => $vehicle->plate,
            'model' => $vehicle->model,
            'owner' => $vehicle->ownerPartner?->name,
            'owner_id' => $vehicle->owner_trucker_id,
            'owner_business_name' => $vehicle->ownerPartner?->business_name,
            'owner_phone' => $vehicle->ownerPartner?->phone,
            'share_bp' => $vehicle->shareRateBp(),
        ];
    }

    public function outstandingAsOf(CarbonInterface $asOf): int
    {
        return $this->truckersOwedAsOf($asOf)
            + $this->spendUnsettledAsOf($asOf)
            + $this->billsUnpaidAsOf($asOf)
            + $this->payroll->owedCentsAsOf($asOf);
    }

    public function alreadyCostedAsOf(CarbonInterface $asOf): int
    {
        return $this->wallet->heldForCostedOwnersAsOf($asOf)
            + $this->payroll->costedOwedAsOf($asOf)
            + $this->servicedBillsOwedAsOf($asOf);
    }

    private function servicedBillsOwedAsOf(CarbonInterface $asOf): int
    {
        $posted = MaintenanceJob::query()
            ->whereNotNull('invoice_id')
            ->where('posted_cents', '>', 0)
            ->whereDate('completed_on', '<=', $asOf->toDateString())
            ->selectRaw('invoice_id, sum(posted_cents) as posted')
            ->groupBy('invoice_id')
            ->pluck('posted', 'invoice_id');

        if ($posted->isEmpty()) {
            return 0;
        }

        return (int) $this->billsOwedAsOf($asOf)
            ->filter(static fn (array $bill): bool => $posted->has($bill['invoice']->getKey()))
            ->sum(static fn (array $bill): int => min($bill['owed_cents'], (int) $posted[$bill['invoice']->getKey()]));
    }

    private function truckersOwedAsOf(CarbonInterface $asOf): int
    {
        return (int) WalletEntry::query()
            ->landed()
            ->whereDate('occurred_on', '<=', $asOf->toDateString())
            ->selectRaw('trucker_id, sum(amount_cents) as balance')
            ->groupBy('trucker_id')
            ->pluck('balance')
            ->filter(static fn ($balance): bool => (int) $balance > 0)
            ->sum();
    }

    private function spendUnsettledAsOf(CarbonInterface $asOf): int
    {
        $date = $asOf->toDateString();
        $nextDay = CarbonImmutable::parse($date, BillingCutoff::TIMEZONE)->addDay()->utc();

        return (int) Expense::query()
            ->where('status', StatusValue::Pending->value)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $ordinary) => $ordinary->whereNull('scheduled_due_on')->whereDate('date', '<=', $date))
                ->orWhere(fn (Builder $scheduled) => $scheduled->whereNotNull('scheduled_due_on')->where('created_at', '<', $nextDay)))
            ->sum('amount_cents');
    }

    private function billsUnpaidAsOf(CarbonInterface $asOf): int
    {
        return (int) $this->billsOwedAsOf($asOf)->sum('owed_cents');
    }

    /** @return Collection<int, array{invoice: Invoice, owed_cents: int}> */
    private function billsOwedAsOf(CarbonInterface $asOf, ?string $start = null, ?string $end = null): Collection
    {
        $date = $asOf->toDateString();

        return Invoice::query()
            ->with('customer:id,name')
            ->where('direction', InvoiceDirection::Payable->value)
            ->where('status', '!=', StatusValue::Cancelled->value)
            ->whereDate('issued_at', '<=', $date)
            ->when($start !== null, fn (Builder $query) => $query->whereDate('issued_at', '>=', $start)->whereDate('issued_at', '<=', $end)
                ->with(['trip' => fn ($trip) => $trip->withTrashed()->select('id', 'vehicle_id')]))
            ->withSum(
                ['allocations as paid_by_then' => static fn (Builder $query) => $query
                    ->whereHas('payment', static fn (Builder $payment) => $payment
                        ->whereDate('paid_on', '<=', $date))],
                'amount_cents',
            )
            ->orderBy('due_at')
            ->get()
            ->map(static function (Invoice $invoice) use ($date): array {
                $settledByFlag = $invoice->status === StatusValue::Paid
                    && ($invoice->paid_at === null || $invoice->paid_at->toDateString() <= $date);

                return [
                    'invoice' => $invoice,
                    'owed_cents' => $settledByFlag ? 0 : max(
                        0,
                        (int) $invoice->amount_cents - (int) ($invoice->paid_by_then ?? 0),
                    ),
                ];
            })
            ->filter(static fn (array $bill): bool => $bill['owed_cents'] > 0)
            ->values();
    }

    /** @return array<string, mixed> */
    private function truckers(): array
    {
        $partners = Trucker::query()->orderBy('name')->get();

        if ($partners->isEmpty()) {
            return $this->group('truckers', 'Truckers', 'fleet', []);
        }

        $byPartner = $this->arrangementsByPartner();

        $truckOwners = array_flip($this->owners->ownerIds());

        $lines = $partners
            ->reject(static fn (Trucker $trucker): bool => isset($truckOwners[$trucker->getKey()]))
            ->map(function (Trucker $trucker) use ($byPartner): ?array {
                $balance = WalletEntry::balanceFor($trucker->getKey());

                if ($balance <= 0) {
                    return null;
                }

                $inFlight = WalletEntry::inFlightFor($trucker->getKey());

                return [
                    'id' => $trucker->getKey(),
                    'name' => $trucker->name,
                    'detail' => $byPartner[$trucker->getKey()] ?? 'Partner trucker',
                    'amount_cents' => $balance,
                    'in_flight_cents' => $inFlight,
                    'due_on' => null,
                    'settle_at' => '/truckers',
                ];
            })
            ->filter()
            ->values()
            ->all();

        return $this->group('truckers', 'Truckers', 'fleet', $lines);
    }

    /** @return array<string, mixed> */
    private function truckOwners(): array
    {
        return $this->group('truck_owners', 'Rented & sub-contracted trucks', 'fleet', $this->owners->owed());
    }

    /** @return array<string, mixed> */
    private function rentedTrucks(): array
    {
        $lines = Expense::query()
            ->with(['vehicle:id,plate,owner_name', 'paymentSource:id,name,last_four'])
            ->whereHas('category', static fn ($query) => $query->where('key', TruckRentService::CATEGORY_KEY))
            ->where('status', StatusValue::Pending->value)
            ->orderByRaw('coalesce(scheduled_due_on, date)')
            ->get()
            ->map(static fn (Expense $expense): array => [
                'id' => $expense->getKey(),
                'name' => $expense->vehicle?->plate ?? 'Rented truck',
                'rent_plate' => $expense->vehicle?->plate,
                'rent_payee' => $expense->payee ?? $expense->vehicle?->owner_name,
                'rent_month' => Carbon::parse($expense->rent_period ?? $expense->date)->format('F Y'),
                'currency' => $expense->currency,
                'recorded_on' => $expense->date?->toDateString(),
                'is_credit_card_charge' => $expense->is_credit_card_charge,
                'credit_card_id' => $expense->is_credit_card_charge ? $expense->payment_source_id : null,
                'credit_card_label' => $expense->creditCardLabel(),
                'detail' => ($expense->is_credit_card_charge ? 'Credit card charge · ' : '')
                    .trim(($expense->payee ?? 'Owner not recorded').' · '.($expense->note ?? '')),
                'amount_cents' => (int) $expense->amount_cents,
                'in_flight_cents' => 0,
                'due_on' => ($expense->scheduled_due_on ?? ($expense->is_credit_card_charge ? null : $expense->date))?->toDateString(),
                'settle_at' => '/expenses',
            ])
            ->values()
            ->all();

        return $this->group('rented_trucks', 'Truck rent', 'fleet', $lines);
    }

    /** @return array<string, mixed> */
    private function supplierBills(CarbonInterface $businessTime): array
    {
        $lines = $this->billsOwedAsOf($businessTime)
            ->map(static fn (array $bill): array => [
                'id' => $bill['invoice']->getKey(),
                'name' => $bill['invoice']->payee ?? $bill['invoice']->number,
                'reference' => $bill['invoice']->number,
                'currency' => $bill['invoice']->currency,
                'recorded_on' => $bill['invoice']->issued_at?->toDateString(),
                'detail' => $bill['invoice']->number,
                'amount_cents' => $bill['owed_cents'],
                'in_flight_cents' => 0,
                'due_on' => $bill['invoice']->due_at?->toDateString(),
                'settle_at' => '/billing',
            ])
            ->values()
            ->all();

        return $this->group('supplier_bills', 'Supplier bills', 'billing', $lines);
    }

    /** @return array<string, mixed> */
    private function payrollOwed(CarbonInterface $businessTime): array
    {
        $lines = array_map(static fn (array $line): array => [
            'id' => $line['id'],
            'name' => $line['name'],
            'detail' => $line['detail'],
            'amount_cents' => $line['amount_cents'],
            'in_flight_cents' => 0,
            'due_on' => $line['due_on'],
            'period_start' => $line['period_start'],
            'settle_at' => $line['settle_at'] ?? '/payroll',
        ], $this->payroll->owedAsOf($businessTime, current: true));

        return $this->group('payroll', 'Payroll', 'badge', $lines);
    }

    /** @return array<int, array<string, mixed>> */
    private function payrollDrafts(): array
    {
        return PayRun::query()->where('status', PayRun::DRAFT)
            ->withSum('lines', 'net_cents')->orderBy('pay_date')->orderBy('id')->get()
            ->map(static fn (PayRun $run): array => [
                'id' => $run->id,
                'reference' => $run->reference,
                'label' => $run->scope()->label(),
                'period' => $run->periodLabel(),
                'planned_pay_date' => $run->pay_date?->toDateString(),
                'net_cents' => (int) $run->lines_sum_net_cents,
                'route' => $run->scope()->route(),
            ])->all();
    }

    /** @return array<string, mixed> */
    private function otherSpend(): array
    {
        $lines = Expense::query()
            ->with(['category:id,name', 'paymentSource:id,name,last_four'])
            ->whereHas('category', static fn ($query) => $query->where('key', '!=', TruckRentService::CATEGORY_KEY))
            ->where('status', StatusValue::Pending->value)
            ->orderByRaw('coalesce(scheduled_due_on, date)')
            ->get()
            ->map(static fn (Expense $expense): array => [
                'id' => $expense->getKey(),
                'name' => $expense->payee ?? $expense->category?->name ?? 'Expense',
                'currency' => $expense->currency,
                'recorded_on' => $expense->date?->toDateString(),
                'is_credit_card_charge' => $expense->is_credit_card_charge,
                'credit_card_id' => $expense->is_credit_card_charge ? $expense->payment_source_id : null,
                'credit_card_label' => $expense->creditCardLabel(),
                'detail' => ($expense->is_credit_card_charge ? 'Credit card charge · ' : '')
                    .($expense->note ?? $expense->category?->name ?? ''),
                'scheduled' => $expense->scheduled_expense_id !== null,
                'amount_cents' => (int) $expense->amount_cents,
                'in_flight_cents' => 0,
                'due_on' => ($expense->scheduled_due_on ?? ($expense->is_credit_card_charge ? null : $expense->date))?->toDateString(),
                'settle_at' => '/expenses',
            ])
            ->all();

        return $this->group('other', 'Other spend', 'wallet', $lines);
    }

    /** @return array<string, string> */
    private function arrangementsByPartner(): array
    {
        return Vehicle::query()
            ->whereNotNull('owner_trucker_id')
            ->get(['owner_trucker_id', 'plate', 'wheels', 'arrangement'])
            ->mapWithKeys(static function (Vehicle $vehicle): array {
                $terms = $vehicle->terms();

                $what = match ($terms) {
                    VehicleArrangement::SubContracted => 'Sub-contractor',
                    VehicleArrangement::RentedShare => $vehicle->wheels === null
                        ? 'Rented truck owner'
                        : "Rented {$vehicle->wheels}-wheeler owner",
                    default => 'Truck owner',
                };

                return [(string) $vehicle->owner_trucker_id => "{$what} · {$vehicle->plate}"];
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function group(string $key, string $label, string $icon, array $lines): array
    {
        $today = now()->toDateString();
        $lines = array_map(static fn (array $line): array => [
            ...$line,
            'overdue' => ($line['due_on'] ?? null) !== null && $line['due_on'] < $today,
        ], $lines);

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'count' => count($lines),
            'total_cents' => array_sum(array_column($lines, 'amount_cents')),
            'in_flight_cents' => array_sum(array_column($lines, 'in_flight_cents')),
            'overdue_count' => count(array_filter(array_column($lines, 'overdue'))),
            'lines' => $lines,
        ];
    }
}
