<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\FinancialStatementService;
use App\Domain\Accounting\Services\GeneralLedgerService;
use App\Domain\Asset\Models\Asset;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Repositories\InvoiceRepository;
use App\Domain\Finance\Services\PayablesService;
use App\Domain\Finance\Services\ReceivablesService;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ShareholderFinanceService
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly ReceivablesService $receivables,
        private readonly PayablesService $payables,
        private readonly GeneralLedgerService $ledger,
        private readonly FinancialStatementService $statements,
    ) {}

    /** @return array{count: int, cost_cents: int, missing_cost_count: int} */
    public function assetTotals(?Builder $query = null): array
    {
        $totals = ($query ?? Asset::query())->toBase()
            ->selectRaw('COUNT(*) AS quantity, COUNT(cost_cents) AS priced, SUM(cost_cents) AS cost')
            ->first();

        return [
            'count' => (int) $totals->quantity,
            'cost_cents' => (int) $totals->cost,
            'missing_cost_count' => (int) $totals->quantity - (int) $totals->priced,
        ];
    }

    public function assetRegister(string $search, string $sort, int $page, int $perPage): array
    {
        $assets = Asset::query();
        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $assets->where(fn (Builder $query) => $query->whereLike('name', $pattern)
                ->orWhereLike('tag', $pattern)
                ->orWhereHas('category', fn (Builder $category) => $category->whereLike('name', $pattern)));
        }

        $totals = $this->assetTotals(clone $assets);
        $lastPage = max(1, (int) ceil($totals['count'] / $perPage));
        $page = min($page, $lastPage);
        match ($sort) {
            'cost' => $assets->orderByRaw('cost_cents IS NULL')->orderByDesc('cost_cents'),
            'name' => $assets->orderBy('name'),
            default => $assets->orderByRaw('purchased_on IS NULL')->orderByDesc('purchased_on'),
        };
        $records = $assets->orderByDesc('id')->forPage($page, $perPage)->with('category:id,name')
            ->get(['id', 'name', 'tag', 'category_id', 'purchased_on', 'cost_cents', 'condition', 'status'])
            ->map(static fn (Asset $asset): array => [
                'id' => $asset->id,
                'name' => $asset->name,
                'tag' => $asset->tag,
                'category' => $asset->category?->name,
                'purchased_on' => $asset->purchased_on?->toDateString(),
                'cost_cents' => $asset->cost_cents,
                'condition' => $asset->condition,
                'status' => $asset->status->value,
            ]);

        return [
            'totals' => $totals, 'records' => $records, 'page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage,
        ];
    }

    /** @return array{billed_cents: int, collected_cents: int, supplier_payments_cents: int} */
    public function billingBetween(CarbonInterface $from, CarbonInterface $to): array
    {
        $billed = Invoice::query()
            ->where('direction', InvoiceDirection::Receivable->value)
            ->where('status', '!=', StatusValue::Cancelled->value)
            ->whereDate('issued_at', '>=', $from->toDateString())
            ->whereDate('issued_at', '<=', $to->toDateString())
            ->sum('amount_cents');

        return [
            'billed_cents' => (int) $billed,
            'collected_cents' => $this->invoices->settledBetween(InvoiceDirection::Receivable, $from, $to),
            'supplier_payments_cents' => $this->invoices->settledBetween(InvoiceDirection::Payable, $from, $to),
        ];
    }

    /** @return array{records: array, page: int, per_page: int, total: int, last_page: int, has_more: bool} */
    public function records(
        string $type,
        CarbonInterface $asOf,
        Carbon $from,
        Carbon $to,
        int $page,
        int $perPage,
        bool $explicitRange = false,
    ): array {
        $paginate = fn (int $page): LengthAwarePaginator => match ($type) {
            'receivables' => $this->receivableRecords($explicitRange ? $to : $asOf, $page, $perPage, $explicitRange ? $from : null),
            'payables' => $this->payableRecords($asOf, $page, $perPage),
            'expenses' => $this->expenseRecords($from, $to, $page, $perPage),
            'payments' => $this->paymentRecords($from, $to, $page, $perPage),
        };
        $records = $paginate($page);
        if ($records->currentPage() > $records->lastPage()) {
            $records = $paginate($records->lastPage());
        }

        return [
            'records' => $records->items(),
            'page' => $records->currentPage(),
            'per_page' => $records->perPage(),
            'total' => $records->total(),
            'last_page' => $records->lastPage(),
            'has_more' => $records->hasMorePages(),
        ];
    }

    private function receivableRecords(CarbonInterface $asOf, int $page, int $perPage, ?Carbon $issuedFrom = null): LengthAwarePaginator
    {
        $records = collect($issuedFrom === null
            ? $this->receivables->linesAsOf($asOf)
            : $this->receivables->pesoInvoiceLinesBetween($issuedFrom, $asOf));

        return $this->paginateCollection($records, $page, $perPage)->through(static fn (array $line): array => [
            'key' => $line['key'],
            'reference' => $line['reference'] ?? $line['record_id'],
            'category' => $line['source'] === 'invoice' ? 'Customer invoice' : 'Trucker balance',
            'date' => $line['issued_at'],
            'due_date' => $line['due_at'],
            'amount_cents' => $line['amount_cents'],
            'currency' => $line['currency'],
            'status' => $line['overdue'] ? 'Overdue' : 'Open',
        ]);
    }

    public function statistics(CarbonInterface $asOf, Carbon $from, Carbon $to): array
    {
        $receivables = collect($this->receivables->linesAsOf($asOf));
        $payables = $this->payableLines($asOf);
        $expenses = $this->statements->incomeStatement($from, $to)['expenses'];
        $payments = $this->paymentsBetween($from, $to)
            ->select('currency', 'direction')
            ->selectRaw('SUM(amount_cents) AS amount_total')
            ->groupBy('currency', 'direction')
            ->get()
            ->groupBy('currency')
            ->map(static fn (Collection $rows, string $currency): array => [
                'currency' => $currency,
                'received_cents' => (int) $rows->firstWhere('direction', InvoiceDirection::Receivable)?->amount_total,
                'paid_cents' => (int) $rows->firstWhere('direction', InvoiceDirection::Payable)?->amount_total,
            ])
            ->values()->all();

        return [
            'receivables' => $this->balanceTotals($receivables, static fn (array $line): bool => $line['overdue']),
            'payables' => $this->balanceTotals($payables, static fn (array $line): bool => $line['status'] === 'Overdue'),
            'expenses' => [
                'currency' => 'PHP',
                'total_cents' => $expenses['total_cents'],
                'groups' => array_map(static fn (array $group): array => [
                    'label' => $group['group'],
                    'amount_cents' => $group['total_cents'],
                ], $expenses['groups']),
            ],
            'payments' => $payments,
        ];
    }

    private function balanceTotals(Collection $records, callable $isOverdue): array
    {
        return $records->groupBy('currency')
            ->map(static function (Collection $lines, string $currency) use ($isOverdue): array {
                $overdue = $lines->filter($isOverdue)->sum('amount_cents');

                return [
                    'currency' => $currency,
                    'overdue_cents' => $overdue,
                    'not_overdue_cents' => $lines->sum('amount_cents') - $overdue,
                ];
            })
            ->values()->all();
    }

    private function payableLines(CarbonInterface $asOf): Collection
    {
        $today = $asOf->toDateString();

        return collect($this->payables->overview(businessTime: $asOf)['groups'])
            ->flatMap(static fn (array $group): array => array_map(static fn (array $line): array => [
                'key' => $group['key'].':'.$line['id'],
                'reference' => $line['reference'] ?? $line['id'],
                'category' => $group['label'],
                'date' => $line['recorded_on'] ?? null,
                'due_date' => $line['due_on'],
                'amount_cents' => (int) $line['amount_cents'],
                'currency' => $line['currency'] ?? 'PHP',
                'status' => $line['due_on'] !== null && $line['due_on'] < $today ? 'Overdue' : 'Open',
                'processing_cents' => (int) $line['in_flight_cents'],
            ], $group['lines']));
    }

    private function payableRecords(CarbonInterface $asOf, int $page, int $perPage): LengthAwarePaginator
    {
        $records = $this->payableLines($asOf)
            ->sortBy(static fn (array $record): array => [$record['due_date'] === null, $record['due_date'], $record['key']]);

        return $this->paginateCollection($records, $page, $perPage);
    }

    private function paginateCollection(Collection $records, int $page, int $perPage): LengthAwarePaginator
    {
        $total = $records->count();
        $page = min($page, max(1, (int) ceil($total / $perPage)));

        return new LengthAwarePaginator($records->forPage($page, $perPage)->values(), $total, $perPage, $page);
    }

    private function expenseRecords(Carbon $from, Carbon $to, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->ledger->postedExpenseRecords($from, $to, $perPage, $page)
            ->through(static fn (JournalLine $line): array => [
                'key' => $line->getKey(),
                'reference' => $line->entry->reference,
                'category' => $line->account->label(),
                'date' => $line->entry->entry_date->toDateString(),
                'amount_cents' => $line->effectOnAccount(),
                'currency' => 'PHP',
                'status' => 'Posted',
            ]);
    }

    private function paymentRecords(Carbon $from, Carbon $to, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->paymentsBetween($from, $to)
            ->with(['invoices' => fn ($query) => $query->select('invoices.id', 'invoices.number')->orderBy('invoices.number')])
            ->orderByDesc('paid_on')
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'paid_on', 'amount_cents', 'direction', 'currency'], 'page', $page)
            ->through(static fn (Payment $payment): array => [
                'key' => $payment->getKey(),
                'reference' => $payment->getKey(),
                'invoice_references' => $payment->invoices->pluck('number')->values()->all(),
                'category' => $payment->direction === InvoiceDirection::Receivable ? 'Customer collection' : 'Supplier payment',
                'date' => $payment->paid_on->toDateString(),
                'amount_cents' => $payment->amount_cents,
                'currency' => $payment->currency,
                'status' => $payment->direction === InvoiceDirection::Receivable ? 'Received' : 'Paid',
            ]);
    }

    private function paymentsBetween(Carbon $from, Carbon $to): Builder
    {
        return Payment::query()
            ->whereDate('paid_on', '>=', $from->toDateString())
            ->whereDate('paid_on', '<=', $to->toDateString());
    }
}
