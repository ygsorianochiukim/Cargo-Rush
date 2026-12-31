<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Services\TripGrid;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\Truck;
use App\Domain\Shared\Support\Money;
use App\Domain\Tenancy\Services\LogoStore;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Vehicle\Services\TruckRentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RentalSettlementPdf
{
    public function __construct(private readonly Tenant $tenant, private readonly LogoStore $logos, private readonly FinanceService $finance, private readonly TripGrid $grid) {}

    public function download(string $payment): Response
    {
        $data = $this->data($payment);

        return Pdf::loadView('pdf.rental-settlement', $data)->setPaper($data['fixed'] ? 'a3' : 'a4', $data['fixed'] ? 'landscape' : 'portrait')
            ->download(($data['fixed'] ? 'SOA-' : 'SOA-and-acknowledgement-').$data['number'].'.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    public function data(string $payment): array
    {
        $company = $this->tenant->company();
        abort_unless($company, 403);
        $movement = DB::table('company_cash_flow_movements')->where('company_id', $company->id)
            ->where('reference', $payment)->whereIn('kind', ['expense_payment', 'owner_payout'])->first();
        abort_unless($movement, 404);
        $source = match (true) {
            $movement->cash_on_hand_cents < 0 => 'Cash on Hand',
            $movement->checking_balance_cents < 0 => 'Checking',
            $movement->savings_balance_cents < 0 => 'Savings',
            default => null,
        };
        $amount = -(int) $movement->cash_on_hand_cents - (int) $movement->checking_balance_cents - (int) $movement->savings_balance_cents;
        abort_unless($source && $amount > 0, 404);

        $fixed = $movement->kind === 'expense_payment';
        $trips = $tripCosts = $costs = [];
        $vehicle = $due = $method = null;
        if ($fixed) {
            $expense = Expense::with(['vehicle.ownerPartner', 'supplier'])->where('cash_flow_payment_id', $payment)
                ->whereHas('category', fn ($category) => $category->where('key', TruckRentService::CATEGORY_KEY))
                ->where('status', 'active')->where('currency', 'PHP')->where('amount_cents', $amount)->firstOrFail();
            $owner = $expense->vehicle?->ownerPartner;
            $payee = $expense->payee ?: $expense->supplier?->name ?: $owner?->business_name ?: $owner?->name ?: $expense->vehicle?->owner_name;
            $plate = $expense->vehicle?->plate;
            $vehicle = implode(' · ', array_filter([
                $expense->vehicle?->model,
                $expense->vehicle?->wheels ? $expense->vehicle->wheels.' wheels' : null,
                $expense->vehicle?->capacity_kg ? number_format($expense->vehicle->capacity_kg).' kg' : null,
            ]));
            $month = CarbonImmutable::parse($expense->rent_period ?? $expense->date);
            [$trips, $tripCosts, $costs] = $this->activity($expense, $month);
            $period = $month->startOfMonth()->format('M j').' - '.$month->endOfMonth()->format('M j, Y');
            $due = ($expense->scheduled_due_on ?? $expense->date)?->format('M j, Y');
            $date = CarbonImmutable::parse($movement->created_at, 'UTC')->setTimezone(BillingCutoff::TIMEZONE)->format('M j, Y');
            $reference = $expense->reference;
            $pending = false;
            $items = [['Truck rental', '1 month', $amount]];
        } else {
            $payout = WalletEntry::with('trucker')->where('kind', 'payout')->whereIn('status', ['paid', 'pending'])
                ->whereNotNull('period_start')->whereNotNull('period_end')->findOrFail($payment);
            $entries = WalletEntry::with('trip.vehicle')->where('settled_by', $payout->id)
                ->where('trucker_id', $payout->trucker_id)->get();
            abort_unless(abs($payout->amount_cents) === $amount && $entries->sum('amount_cents') === $amount,
                409, 'The owner statement no longer matches this payout.');
            $payee = $payout->trucker?->business_name ?: $payout->trucker?->name;
            $plate = $entries->pluck('trip.vehicle.plate')->filter()->unique()->implode(', ');
            $period = $payout->period_start->format('M j, Y').' - '.$payout->period_end->format('M j, Y');
            $method = $payout->method ? ucfirst(str_replace('_', ' ', $payout->method)) : null;
            $date = $payout->occurred_on->format('M j, Y');
            $reference = $payout->reference;
            $pending = $payout->isInFlight();
            $items = $entries->sortBy('occurred_on')->map(fn (WalletEntry $entry) => [
                $entry->amount_cents < 0 ? ($entry->note ?: 'Cutoff deductions') : 'Owner share · '.($entry->trip?->reference ?: $entry->occurred_on->format('M j, Y')),
                implode(' · ', array_filter([$entry->occurred_on->format('M j, Y'), $entry->trip?->vehicle?->plate])),
                $entry->amount_cents,
            ])->values()->all();
        }

        $branded = ! in_array($company->code, ['cargo-rush', 'cargorush', 'cargorush-trucking-services'], true);
        $logo = $branded ? $this->logos->dataUri($company->logo_path) : null;

        return [
            ...compact('company', 'source', 'amount', 'payee', 'plate', 'period', 'date', 'reference', 'pending', 'items'),
            ...compact('fixed', 'vehicle', 'due', 'method', 'logo'),
            ...compact('branded', 'trips', 'tripCosts', 'costs'),
            'words' => Money::inWords($amount),
            'number' => 'SET-'.str_pad((string) $movement->id, 6, '0', STR_PAD_LEFT),
        ];
    }

    private function activity(Expense $rent, CarbonImmutable $month): array
    {
        $vehicleId = $rent->vehicle_id ?? $rent->truck?->vehicle_id;
        $truckId = $rent->truck_id ?? ($vehicleId ? Truck::where('vehicle_id', $vehicleId)->value('id') : null);
        if (! $vehicleId && ! $truckId) {
            return [[], [], []];
        }

        $from = Carbon::instance($month->startOfMonth());
        $to = Carbon::instance($month->endOfMonth());
        $trips = $vehicleId ? Trip::where('vehicle_id', $vehicleId)->where('status', 'delivered')
            ->where(fn ($q) => $q->whereHas('deliveryLog', fn ($log) => $log->whereBetween('delivered_at', [$from, $to]))
                ->orWhere(fn ($fallback) => $fallback->whereDoesntHave('deliveryLog', fn ($log) => $log->whereNotNull('delivered_at'))
                    ->whereBetween('scheduled_at', [$from, $to])))
            ->with([
                'deliveryLog:id,trip_id,delivered_at,fuel_paid_by_owner,fuel_litres,fuel_cost_cents', 'pricingZone:id,code', 'additionalZone:id,code',
                'vehicle.size', 'truckerVehicle.size', 'truckSize:id,cbm', 'customerRate:id,zone_rate',
            ])->get() : collect();
        $trips = $trips->map(fn (Trip $trip) => [
            ...$this->grid->row($trip),
            'driver_salary' => $trip->driver_salary_cents,
            'helper_salary' => $trip->helper_salary_cents,
            'litres' => $trip->deliveryLog?->fuel_litres,
            'fuel_cost' => $trip->deliveryLog?->fuel_cost_cents,
            'allowance' => $trip->totalAllowanceCents(),
            'date' => ($trip->deliveryLog?->delivered_at ?? $trip->scheduled_at)->toDateString(),
            'price' => $trip->price_cents,
            'currency' => $trip->currency,
            'display_rate' => $trip->price_cents === null ? '-' : ($trip->currency ?: 'PHP').' '.number_format($trip->price_cents / 100, 2),
        ])->sortBy([['date', 'asc'], ['reference', 'asc']])->values()->all();

        // Use the truck report's fuel reconciliation and exclude the rental itself.
        $row = $truckId ? collect($this->finance->pnlByTruck($from, $to))->firstWhere('truck.id', $truckId) : null;
        $tripCosts = array_filter([
            'Trip fuel' => array_sum(array_column($trips, 'fuel_cost')),
            'Driver salary' => array_sum(array_column($trips, 'driver_salary')),
            'Helper salary' => array_sum(array_column($trips, 'helper_salary')),
            'Allowance' => array_sum(array_column($trips, 'allowance')),
        ]);

        // Fuel Monitoring is already included in the truck ledger's fuel figure.
        $logged = $row['fuel_log_cents'] ?? 0;
        $costs = array_filter([
            'Fuel Monitoring' => $logged,
            'Maintenance' => $row['maintenance_cents'] ?? 0,
            'Owner share' => $row['owner_share_cents'] ?? 0,
        ]);
        if ($row) {
            foreach (['fuel' => 'Trip fuel', 'driver_salary' => 'Driver salary',
                'helper_salary' => 'Helper salary', 'allowance' => 'Allowance'] as $key => $label) {
                $ledger = $row[$key.'_cents'] - ($key === 'fuel' ? $logged : 0);
                $difference = $ledger - ($tripCosts[$label] ?? 0);
                if ($difference !== 0) {
                    $costs[$label.' · Ledger difference'] = $difference;
                }
            }
        }
        // Include the last day even when the database stores the date with a time.
        $other = Expense::counted()->where('date', '>=', $from->toDateString())
            ->where('date', '<', $month->startOfMonth()->addMonth()->toDateString())
            ->where('currency', 'PHP')->whereDoesntHave('category', fn ($q) => $q->where('key', TruckRentService::CATEGORY_KEY))
            ->where(function ($q) use ($truckId, $vehicleId) {
                if ($truckId) {
                    $q->where('truck_id', $truckId);
                }
                if ($vehicleId) {
                    $q->orWhere('vehicle_id', $vehicleId)->orWhereHas('trip', fn ($trip) => $trip->where('vehicle_id', $vehicleId));
                }
            })->with('category:id,name')->get();
        foreach ($other as $expense) {
            $label = $expense->category?->name ?: 'Other expenses';
            $costs[$label] = ($costs[$label] ?? 0) + $expense->amount_cents;
        }

        return [$trips, $tripCosts, $costs];
    }
}
