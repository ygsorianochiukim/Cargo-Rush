<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\DTO\InvoiceData;
use App\Domain\Billing\DTO\TaxBreakdown;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Repositories\InvoiceRepository;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Customer\Models\Customer;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Trip\Models\Trip;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BillingService
{
    public const MAX_BILLING_NUMBER = 999_999_999;

    public function __construct(
        private readonly SafeexpressTripCharges $tripCharges,
        private readonly InvoiceRepository $invoices,
        private readonly TaxService $tax,
        private readonly PaymentService $payments,
        private readonly RateBook $rates,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->invoices->paginate($filters, $perPage);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Invoice>
     */
    public function all(array $filters = []): Collection
    {
        return $this->invoices->all($filters);
    }

    public function create(InvoiceData $data): Invoice
    {
        $attributes = $data->persistable();

        if (($attributes['status'] ?? null) !== StatusValue::Cancelled->value) {
            $attributes['status'] = isset($attributes['due_at']) && Carbon::parse($attributes['due_at'])->lt(today())
                ? StatusValue::Overdue->value
                : StatusValue::Pending->value;
        }

        return Invoice::create([
            ...$attributes,
            ...$this->taxFor($attributes)->columns(),
        ])->refresh();
    }

    /** @throws ValidationException */
    public function update(Invoice $invoice, InvoiceData $data): Invoice
    {
        return DB::transaction(function () use ($invoice, $data): Invoice {
            $invoice = Invoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            $attributes = $data->persistable();
            $paid = (int) $invoice->allocations()->sum('amount_cents');

            $cancelling = $data->wasGiven('status') && $data->status === StatusValue::Cancelled;
            $staysCancelled = ! $data->wasGiven('status') && $invoice->status === StatusValue::Cancelled;

            if ($cancelling && $paid > 0) {
                throw ValidationException::withMessages([
                    'status' => [sprintf(
                        '%s has %s paid against it. Remove the payment first, then cancel it.',
                        $invoice->number,
                        number_format($paid / 100, 2),
                    )],
                ]);
            }

            if ($cancelling) {
                $this->tripCharges->remove($invoice);
            }

            $rechargeable = $data->wasGiven('amount_cents')
                || $data->wasGiven('customer_id')
                || $data->wasGiven('direction');

            if ($rechargeable) {
                $tax = $this->taxFor([
                    'amount_cents' => $attributes['amount_cents'] ?? $invoice->taxBaseCents(),
                    'customer_id' => $attributes['customer_id'] ?? $invoice->customer_id,
                    'direction' => $attributes['direction'] ?? $invoice->direction->value,
                ], deferVat: $invoice->trip_id !== null && $invoice->billed_at === null && $paid === 0);

                if ($tax->dueCents() < $paid) {
                    throw ValidationException::withMessages([
                        'amount_cents' => [sprintf(
                            '%s already has %s paid against it, which is more than the new amount leaves due. '
                            .'Remove or reduce the payment first.',
                            $invoice->number,
                            number_format($paid / 100, 2),
                        )],
                    ]);
                }

                $attributes = [...$attributes, ...$tax->columns()];
            }

            $attributes['status'] = $cancelling || $staysCancelled
                ? StatusValue::Cancelled->value
                : StatusValue::Pending->value;
            if ($cancelling || $invoice->status === StatusValue::Cancelled) {
                $attributes['billed_at'] = null;
                $attributes['billing_number'] = null;
            }

            $invoice->update($attributes);

            return $attributes['status'] === StatusValue::Cancelled->value
                ? $invoice->refresh()
                : $this->payments->refreshInvoice($invoice->refresh());
        });
    }

    /** @param array<string, mixed> $attributes */
    private function taxFor(array $attributes, bool $deferVat = false): TaxBreakdown
    {
        $direction = $attributes['direction'] ?? InvoiceDirection::Receivable->value;

        return $this->tax->on(
            (int) ($attributes['amount_cents'] ?? 0),
            isset($attributes['customer_id']) ? Customer::find($attributes['customer_id']) : null,
            $direction instanceof InvoiceDirection ? $direction : InvoiceDirection::from((string) $direction),
            deferVat: $deferVat,
        );
    }

    /** @throws ValidationException */
    public function delete(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            $invoice = Invoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            $paid = (int) $invoice->allocations()->sum('amount_cents');

            if ($paid > 0) {
                throw ValidationException::withMessages([
                    'invoice' => [sprintf(
                        '%s has %s paid against it. Remove the payment first, then delete it.',
                        $invoice->number,
                        number_format($paid / 100, 2),
                    )],
                ]);
            }

            $this->invoices->delete($invoice);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function settle(Invoice $invoice, array $attributes = [], ?int $userId = null): Invoice
    {
        if ($invoice->balanceCents() <= 0) {
            return $invoice;
        }

        $this->payments->settle($invoice, $attributes, $userId);

        return $invoice->refresh();
    }

    /**
     * @param  list<string>  $ids
     * @return EloquentCollection<int, Invoice>
     */
    public function updateTripBilling(array $ids, string $action, array $payment, ?int $userId, ?array $billingNumbers = null): EloquentCollection
    {
        return DB::transaction(function () use ($ids, $action, $payment, $userId, $billingNumbers): EloquentCollection {
            if ($billingNumbers !== null) {
                abort_if(count($billingNumbers) !== count($ids) || array_diff($ids, array_keys($billingNumbers)), 422, 'Enter an invoice number for every selected billing sheet.');
            }
            $invoices = Invoice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($invoices->count() === count($ids), 422, 'One or more selected invoices are unavailable.');

            $newlyBilled = new EloquentCollection;
            $billedAt = now();
            foreach ($invoices as $invoice) {
                $status = $invoice->tripBillingStatus();
                abort_if($status === null, 422, "{$invoice->number} is not an active trip invoice.");

                if ($billingNumbers !== null && $status !== 'pending') {
                    abort_unless($invoice->billing_number === $billingNumbers[$invoice->id], 422, 'A selected trip was already billed under another invoice number.');
                }
                if ($action === 'billed' && $status === 'pending') {
                    app(BillingFuel::class)->beforeBilling($invoice);
                    $this->tripCharges->apply($invoice);
                    $newlyBilled->push($invoice);
                } elseif ($action === 'paid' && $status !== 'paid') {
                    abort_unless($status === 'billed', 422, "Mark {$invoice->number} as billed before recording payment.");
                    if ($invoice->balanceCents() > 0) {
                        $this->payments->settle($invoice, $payment, $userId);
                    } else {
                        $this->payments->refreshInvoice($invoice);
                    }
                }
            }

            if ($newlyBilled->isNotEmpty()) {
                $newlyBilled->loadMissing(['trip.deliveryLog']);
                $groups = $newlyBilled->groupBy(BillingCutoff::sheetGroupKey(...));
                $company = Company::query()->lockForUpdate()->findOrFail($newlyBilled->first()->company_id);
                $next = (int) $company->next_billing_number;
                $last = (int) $company->last_billing_number;
                abort_if($billingNumbers === null && $next + $groups->count() - 1 > self::MAX_BILLING_NUMBER, 422, 'The billing invoice number sequence is full.');

                foreach ($groups as $group) {
                    if ($billingNumbers === null) {
                        $number = str_pad((string) $next, 3, '0', STR_PAD_LEFT);
                    } else {
                        $number = $billingNumbers[$group->first()->id];
                        abort_unless($group->every(fn (Invoice $invoice): bool => $billingNumbers[$invoice->id] === $number), 422, 'Use one invoice number per billing sheet.');
                        $canonical = (string) (int) $number;
                        $aliases = array_map(fn (int $width): string => str_pad($canonical, $width, '0', STR_PAD_LEFT), range(strlen($canonical), 9));
                        $used = Invoice::withTrashed()->where('company_id', $company->id)->whereIn('billing_number', $aliases)->lockForUpdate()->first(['id']);
                        abort_if($used !== null, 422, "Invoice number {$number} is already in use.");
                    }
                    $last = max($last, (int) $number);
                    $next = max($next, $last + 1);
                    $this->applyInvoiceVat($group);
                    foreach ($group as $invoice) {
                        $invoice->forceFill(['billed_at' => $billedAt, 'billing_number' => $number])->save();
                    }
                }

                $company->forceFill(['next_billing_number' => $next, 'last_billing_number' => $last])->save();
                app(InvoiceEmailService::class)->queueBilled($newlyBilled, $userId);
            }

            return $invoices;
        }, 3);
    }

    public function revertCutoff(array $cutoff, ?string $customerId, array $invoiceIds): void
    {
        DB::transaction(function () use ($cutoff, $customerId, $invoiceIds): void {
            $invoices = BillingCutoff::receivables($cutoff)->where('customer_id', $customerId)
                ->whereNotNull('billed_at')->where('status', '!=', StatusValue::Cancelled->value)
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($invoices as $invoice) {
                abort_if($invoice->isPaid() || $invoice->paidCents() > 0, 422, "Invoice {$invoice->number} has a payment. Resolve its payment before reverting this cutoff.");
            }
            abort_if($invoices->count() !== count($invoiceIds) || array_diff($invoiceIds, $invoices->modelKeys()), 409, 'The billed trips changed. Refresh billing and review the cutoff again.');

            $includesVat = $this->rates->pricesIncludeVat();
            foreach ($invoices as $invoice) {
                $this->tripCharges->remove($invoice);
                $invoice->billed_at = null;
                $invoice->billing_number = null;
                if (! $includesVat) {
                    $invoice->amount_cents = $invoice->net_amount_cents ?? ($invoice->amount_cents - $invoice->vat_cents);
                    $invoice->vat_cents = 0;
                }
                $invoice->save();
            }
        }, 3);
    }

    /** @param EloquentCollection<int, Invoice> $group */
    private function applyInvoiceVat(EloquentCollection $group): void
    {
        if ($this->rates->pricesIncludeVat()) {
            return;
        }

        $vat = $this->tax->tripInvoiceVat($group);
        foreach ($group as $invoice) {
            $tripVat = $vat[$invoice->id];
            $invoice->forceFill([
                'vat_cents' => $tripVat,
                'amount_cents' => (int) $invoice->net_amount_cents + $tripVat,
            ]);
        }
    }

    /** @return array<string, mixed> */
    public function aging(InvoiceDirection $direction = InvoiceDirection::Receivable): array
    {
        $buckets = ['current' => 0, '1_30' => 0, '31_60' => 0, '61_90' => 0, 'over_90' => 0];
        $byCustomer = [];

        foreach ($this->invoices->outstandingInvoices($direction) as $invoice) {
            $balance = $invoice->balanceCents();

            if ($balance <= 0) {
                continue;
            }

            $daysLate = (int) now()->startOfDay()->diffInDays($invoice->due_at, false) * -1;

            $bucket = match (true) {
                $daysLate <= 0 => 'current',
                $daysLate <= 30 => '1_30',
                $daysLate <= 60 => '31_60',
                $daysLate <= 90 => '61_90',
                default => 'over_90',
            };

            $buckets[$bucket] += $balance;

            $name = $invoice->counterparty();

            $byCustomer[$name] ??= [
                'counterparty' => $name,
                'total_cents' => 0,
                ...array_fill_keys(array_keys($buckets), 0),
            ];

            $byCustomer[$name][$bucket] += $balance;
            $byCustomer[$name]['total_cents'] += $balance;
        }

        usort($byCustomer, static fn (array $a, array $b): int => $b['total_cents'] <=> $a['total_cents']);

        return [
            'buckets' => $buckets,
            'total_cents' => array_sum($buckets),
            'by_counterparty' => array_values($byCustomer),
            'currency' => 'PHP',
        ];
    }

    public function reopenForTrip(Trip $trip, CarbonInterface $at): ?Invoice
    {
        $invoice = Invoice::query()
            ->where('trip_id', $trip->id)
            ->where('direction', InvoiceDirection::Receivable->value)
            ->where('status', StatusValue::Cancelled->value)
            ->first();

        if ($invoice === null || $trip->customer_id === null || (int) $trip->price_cents <= 0) {
            return $invoice;
        }

        $issued = Carbon::instance($at);

        return $this->update($invoice, InvoiceData::fromArray([
            'customer_id' => $trip->customer_id,
            'amount_cents' => (int) $trip->price_cents,
            'currency' => $trip->currency ?? $invoice->currency,
            'issued_at' => $issued->toDateString(),
            'due_at' => $issued->copy()->addDays($this->rates->billingTermsDays())->toDateString(),
            'status' => StatusValue::Pending->value,
        ]));
    }

    public function raiseForTrip(Trip $trip, ?CarbonInterface $at = null): ?Invoice
    {
        PricingService::mustBePriced($trip);

        if ($trip->customer_id === null || $trip->price_cents <= 0) {
            return null;
        }

        $existing = Invoice::withTrashed()
            ->where('trip_id', $trip->id)
            ->where('direction', InvoiceDirection::Receivable->value)
            ->first();

        if ($existing !== null) {
            return $existing->trashed() ? null : $existing;
        }

        $issued = $at !== null ? Carbon::instance($at) : now();

        $tax = $this->tax->on($trip->price_cents, $trip->customer, InvoiceDirection::Receivable, deferVat: true);

        try {
            return DB::transaction(fn (): Invoice => Invoice::create([
                'customer_id' => $trip->customer_id,
                'trip_id' => $trip->id,
                'issued_at' => $issued->toDateString(),
                'due_at' => $issued->copy()->addDays($this->rates->billingTermsDays())->toDateString(),
                'currency' => $trip->currency,
                'direction' => InvoiceDirection::Receivable->value,
                'status' => StatusValue::Pending->value,
                ...$tax->columns(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            return Invoice::where('trip_id', $trip->id)
                ->where('direction', InvoiceDirection::Receivable->value)
                ->first() ?? throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function totals(): array
    {
        $receivable = $this->invoices->outstanding(InvoiceDirection::Receivable);
        $payable = $this->invoices->outstanding(InvoiceDirection::Payable);

        return [
            'receivable_cents' => $receivable,
            'payable_cents' => $payable,
            'net_position_cents' => $receivable - $payable,
            'collected_cents' => $this->invoices->collected(InvoiceDirection::Receivable),
            'currency' => 'PHP',
        ];
    }

    public function reconcileOverdue(): int
    {
        $count = 0;

        foreach ($this->invoices->pendingPastDue()->select('id')->lazyById() as $candidate) {
            $count += DB::transaction(function () use ($candidate): int {
                $invoice = $this->invoices->pendingPastDue()->lockForUpdate()->find($candidate->getKey());
                if ($invoice === null) {
                    return 0;
                }

                if (! $invoice->update(['status' => StatusValue::Overdue->value])) {
                    throw new RuntimeException('Could not update overdue invoice '.$invoice->number.'.');
                }

                return 1;
            }, 3);
        }

        return $count;
    }
}
