<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Models\Expense;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\TripAllowanceCashFlow;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Vehicle\Services\TruckRentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PayablesHistory
{
    private const LABELS = [
        'owner_payout' => 'Owner payout', 'trucker_payout' => 'Trucker payout',
        'supplier_payment' => 'Supplier payment', 'supplier_payment_reversal' => 'Supplier payment',
        'expense_payment' => 'Expense', 'expense_payment_reversal' => 'Expense',
        'thirteenth_month_pay' => '13th Month Pay',
        'payroll_payment' => 'Payroll', 'payroll_remittance' => 'Payroll remittance',
        TripAllowanceCashFlow::KIND => 'Trip allowance',
    ];

    public function __construct(private readonly Tenant $tenant) {}

    public function forMonth(string $month): array
    {
        $company = $this->tenant->company();
        abort_unless($company, 403);
        $start = CarbonImmutable::parse($month.'-01', BillingCutoff::TIMEZONE);
        $end = $start->addMonth();
        $events = DB::table('company_cash_flow_movements')
            ->where('company_id', $company->id)->whereIn('kind', array_keys(self::LABELS))
            ->where('created_at', '>=', $start->utc())->where('created_at', '<', $end->utc())
            ->orderByDesc('id')->get();

        // Resolve references in batches, including deleted documents for reversal history.
        $ids = fn (string ...$kinds) => $events->whereIn('kind', $kinds)->pluck('reference')->unique()->values();
        $runs = PayRun::withTrashed()->whereKey($ids('payroll_payment', 'payroll_remittance'))->get()->keyBy('id');
        $expenses = Expense::withTrashed()->with(['category:id,name,key', 'paymentSource:id,name,last_four'])
            ->whereIn('cash_flow_payment_id', $ids('expense_payment', 'expense_payment_reversal'))->get()->keyBy('cash_flow_payment_id');
        $payments = Payment::withTrashed()->with('customer:id,name')
            ->whereKey($ids('supplier_payment', 'supplier_payment_reversal'))->get()->keyBy('id');
        $wallet = WalletEntry::withTrashed()->with('trucker:id,name')
            ->whereKey($ids('owner_payout', 'trucker_payout'))->get()->keyBy('id');
        $trips = Trip::withTrashed()->whereKey($ids(TripAllowanceCashFlow::KIND)
            ->map(fn ($key) => explode('-', $key)[0]))->pluck('reference', 'id');

        $rows = collect();
        foreach ($events as $event) {
            $key = $event->reference;
            $amount = -(int) $event->cash_on_hand_cents - (int) $event->checking_balance_cents - (int) $event->savings_balance_cents;
            $source = match (true) {
                (int) $event->cash_on_hand_cents !== 0 => 'Cash on Hand',
                (int) $event->checking_balance_cents !== 0 => 'Checking',
                default => 'Savings',
            };
            $run = $runs->get($key);
            $expense = $expenses->get($key);
            $payment = $payments->get($key);
            $payout = $wallet->get($key);
            $reference = $run?->reference ?? $expense?->reference ?? $payment?->reference ?? $payout?->reference
                ?? $trips->get(explode('-', $key)[0]) ?? $key;
            $detail = $run?->periodLabel() ?? $expense?->payee ?? $expense?->category?->name
                ?? $payment?->customer?->name ?? $payout?->trucker?->name;
            if ($card = $expense?->creditCardLabel()) {
                $detail = implode(' / ', array_filter([$card, $detail]));
            }
            $rows->push([
                'id' => 'movement-'.$event->id,
                'document_id' => match ($event->kind) {
                    'expense_payment' => $expense?->category?->key === TruckRentService::CATEGORY_KEY && ! $expense->trashed()
                        ? $key : null,
                    'owner_payout' => $payout && ! $payout->trashed() ? $key : null,
                    default => null,
                },
                'date' => CarbonImmutable::parse($event->created_at, 'UTC')->setTimezone(BillingCutoff::TIMEZONE)->toDateString(),
                'category' => self::LABELS[$event->kind], 'reference' => $reference, 'detail' => $detail,
                'source' => $source, 'budget_subcategory' => $event->budget_subcategory,
                'amount_cents' => $amount, 'currency' => 'PHP',
                'status' => $amount < 0 ? 'Reversal' : ($payout?->isInFlight() ? 'In transit' : 'Paid'),
            ]);
        }

        // Earlier payments can predate funding-source tracking. Exclude linked payments
        // across all months, including those posted to Cash Flow on a later date.
        $unlinked = fn (string $table, array $kinds) => fn ($query) => $query
            ->from('company_cash_flow_movements')->where('company_id', $company->id)
            ->whereIn('kind', $kinds)->whereColumn('reference', $table.'.id');
        $dates = [$start->toDateString(), $end->subDay()->toDateString()];
        foreach (Payment::with('customer:id,name')->where('direction', 'payable')->whereBetween('paid_on', $dates)
            ->whereNotExists($unlinked('payments', ['supplier_payment']))->get() as $payment) {
            $rows->push($this->legacy('supplier_payment', $payment->id, $payment->paid_on->toDateString(),
                $payment->reference, $payment->customer?->name, $payment->amount_cents, $payment->currency));
        }
        foreach (WalletEntry::with('trucker:id,name')->landed()->where('kind', 'payout')->whereBetween('occurred_on', $dates)
            ->whereNotExists($unlinked('trucker_wallet_entries', ['owner_payout', 'trucker_payout']))->get() as $payout) {
            $rows->push($this->legacy($payout->period_start ? 'owner_payout' : 'trucker_payout', $payout->id,
                $payout->occurred_on->toDateString(), $payout->reference, $payout->trucker?->name, abs($payout->amount_cents)));
        }
        foreach (PayRun::with('lines')->where('status', PayRun::PAID)->where('paid_at', '>=', $start->utc())
            ->where('paid_at', '<', $end->utc())->whereNotExists($unlinked('pay_runs', ['payroll_payment']))->get() as $run) {
            $rows->push($this->legacy('payroll_payment', $run->id, $run->paid_at->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString(),
                $run->reference, $run->periodLabel(), $run->netCents()));
        }
        foreach (PayRun::with('lines')->whereBetween('remitted_on', $dates)
            ->whereNotExists($unlinked('pay_runs', ['payroll_remittance']))->get() as $run) {
            $rows->push($this->legacy('payroll_remittance', $run->id, $run->remitted_on->toDateString(),
                $run->reference, $run->periodLabel(), $run->owedToAgenciesCents()));
        }

        return $rows->sortByDesc('date')->values()->all();
    }

    private function legacy(string $kind, string $id, string $date, ?string $reference, ?string $detail, int $amount, string $currency = 'PHP'): array
    {
        return [
            'id' => $kind.'-'.$id, 'date' => $date, 'category' => self::LABELS[$kind],
            'reference' => $reference ?: $id, 'detail' => $detail, 'source' => 'Not recorded',
            'amount_cents' => $amount, 'currency' => $currency, 'status' => 'Paid',
        ];
    }
}
