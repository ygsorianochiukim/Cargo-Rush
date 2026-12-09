<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\GeneralLedgerService;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Repositories\InvoiceRepository;
use App\Domain\Finance\Services\PayablesService;
use App\Domain\Finance\Services\ReceivablesService;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use Carbon\CarbonInterface;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;

class ShareholderFinanceService
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly ReceivablesService $receivables,
        private readonly PayablesService $payables,
        private readonly GeneralLedgerService $ledger,
    ) {}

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

    /** @return array{records: array, has_more: bool} */
    public function records(string $type, CarbonInterface $asOf, Carbon $from, Carbon $to, int $page): array
    {
        $records = match ($type) {
            'receivables' => $this->receivableRecords($asOf, $page),
            'payables' => $this->payableRecords($asOf, $page),
            'expenses' => $this->expenseRecords($from, $to, $page),
            'payments' => $this->paymentRecords($from, $to, $page),
        };

        return ['records' => $records->items(), 'has_more' => $records->hasMorePages()];
    }

    private function receivableRecords(CarbonInterface $asOf, int $page): Paginator
    {
        $records = array_slice($this->receivables->linesAsOf($asOf), ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE + 1);

        return (new Paginator($records, self::PAGE_SIZE, $page))->through(static fn (array $line): array => [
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

    private function payableRecords(CarbonInterface $asOf, int $page): Paginator
    {
        $today = $asOf->toDateString();
        $records = collect($this->payables->overview(businessTime: $asOf)['groups'])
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
            ], $group['lines']))
            ->sortBy(static fn (array $record): array => [$record['due_date'] === null, $record['due_date'], $record['key']])
            ->slice(($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE + 1)->values();

        return new Paginator($records, self::PAGE_SIZE, $page);
    }

    private function expenseRecords(Carbon $from, Carbon $to, int $page): Paginator
    {
        return $this->ledger->postedExpenseRecords($from, $to, self::PAGE_SIZE, $page)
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

    private function paymentRecords(Carbon $from, Carbon $to, int $page): Paginator
    {
        return Payment::query()
            ->with(['invoices' => fn ($query) => $query->select('invoices.id', 'invoices.number')->orderBy('invoices.number')])
            ->whereDate('paid_on', '>=', $from->toDateString())
            ->whereDate('paid_on', '<=', $to->toDateString())
            ->orderByDesc('paid_on')
            ->orderByDesc('id')
            ->simplePaginate(self::PAGE_SIZE, ['id', 'paid_on', 'amount_cents', 'direction', 'currency'], 'page', $page)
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
}
