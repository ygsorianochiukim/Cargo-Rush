<?php

declare(strict_types=1);

namespace App\Domain\Billing\Controllers;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Requests\InvoiceRequest;
use App\Domain\Billing\Resources\InvoiceResource;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\BillingSheet;
use App\Domain\Billing\Services\InvoiceDocumentService;
use App\Domain\Billing\Services\SafeexpressCharges;
use App\Domain\Billing\Services\StatementOfAccountService;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Customer\Models\Customer;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Printing\Printables\InvoicePrintable;
use App\Domain\Printing\Services\PrintRenderer;
use App\Domain\Shared\Enums\BookingSource;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\Models\Trip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillingController extends ApiController
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly SafeexpressCharges $charges,
        private readonly InvoiceDocumentService $documents,
        private readonly StatementOfAccountService $statements,
    ) {}

    public function statement(Request $request, Customer $customer): JsonResponse
    {
        $direction = $request->string('direction')->toString() === InvoiceDirection::Payable->value
            ? InvoiceDirection::Payable
            : InvoiceDirection::Receivable;

        return $this->payload($this->statements->forCustomer(
            $customer,
            $this->date($request, 'from'),
            $this->date($request, 'to'),
            $direction,
        ));
    }

    private function date(Request $request, string $key): ?Carbon
    {
        $value = trim((string) $request->query($key, ''));

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public function document(Invoice $invoice): JsonResponse
    {
        return $this->payload($this->documents->build($invoice));
    }

    public function documentPdf(Invoice $invoice, InvoicePrintable $printable, PrintRenderer $renderer): Response
    {
        $doc = $this->documents->build($invoice);

        return $renderer->download($printable, $printable->data($doc), ($doc['document']['number'] ?? 'invoice').'.pdf');
    }

    public function reprint(Request $request, BillingSheet $sheet, InvoicePrintable $printable, PrintRenderer $renderer): Response
    {
        $data = $request->validate([
            'invoice_ids' => ['required', 'array', 'list'],
            'invoice_ids.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'format' => ['required', 'in:billing-sheet,invoice'],
        ]);

        $invoices = Invoice::query()->with('trip.deliveryLog')->whereKey($data['invoice_ids'])->orderBy('id')->get();
        abort_unless($invoices->count() === count($data['invoice_ids']), 422, 'One or more selected invoices are unavailable.');

        if ($data['format'] === 'invoice') {
            if ($invoices->count() === 1) {
                return $this->documentPdf($invoices->first(), $printable, $renderer);
            }

            return $renderer->downloadParts($invoices->map(
                fn (Invoice $invoice): array => [$printable, $printable->data($this->documents->build($invoice))],
            )->all(), 'invoices.pdf');
        }

        $printableTrip = static fn (Invoice $invoice): bool => in_array($invoice->tripBillingStatus(), ['billed', 'paid'], true)
            && BillingCutoff::forInvoice($invoice) !== null;
        abort_unless($invoices->every($printableTrip), 422, 'Select billed or paid trip invoices for a billing sheet.');

        $numbers = $invoices->pluck('billing_number')->filter()->unique()->values();
        if ($numbers->isNotEmpty()) {
            $groups = $invoices->map(BillingCutoff::sheetGroupKey(...))->flip();
            $related = Invoice::query()->with('trip.deliveryLog')->whereIn('billing_number', $numbers)->orderBy('id')->get()
                ->filter(static fn (Invoice $invoice): bool => $printableTrip($invoice)
                    && $groups->has(BillingCutoff::sheetGroupKey($invoice)));
            $invoices = $invoices->merge($related)->values();
        }

        return $sheet->download($invoices);
    }

    public function downloadCutoff(Request $request, BillingSheet $sheet): Response
    {
        $data = $request->validate([
            'cutoff' => ['required', 'date_format:Y-m-d'],
            'customer_id' => ['sometimes', 'required', 'string', 'max:26'],
        ]);
        if (isset($data['customer_id'])) {
            $cutoff = BillingCutoff::forAccount($data['cutoff'], $data['customer_id']);
            $query = BillingCutoff::receivables($cutoff)
                ->where('customer_id', $data['customer_id'] === 'unassigned' ? null : $data['customer_id']);
        } else {
            $date = Carbon::parse($data['cutoff'], BillingCutoff::TIMEZONE);
            $calendars = BillingCutoff::calendars();
            $query = Invoice::query()->where(function ($query) use ($date, $calendars): void {
                foreach (array_keys($calendars) as $calendar) {
                    $cutoff = BillingCutoff::forCalendar($date, $calendar);
                    $invoices = BillingCutoff::calendarInvoices($cutoff, $calendar, $calendars);
                    if ($invoices !== null) {
                        $query->orWhereIn('id', $invoices->select('id'));
                    }
                }
            });
        }
        $invoices = $query->where('status', '!=', StatusValue::Cancelled->value)
            ->with('trip.deliveryLog')
            ->orderBy('id')
            ->get();

        abort_if($invoices->isEmpty(), 404, 'There are no active trip invoices for this cutoff.');

        $customer = isset($data['customer_id']) ? Str::slug($invoices->first()->counterparty()).'-' : '';
        $periods = $invoices->loadMissing('customer')->map(BillingCutoff::forInvoice(...));
        $cutoff = ['start' => $periods->min('start'), 'end' => $periods->max('end')];
        $filename = "billing-cutoff-{$customer}{$cutoff['start']}-to-{$cutoff['end']}.pdf";

        return $sheet->document($sheet->html($invoices))->download($filename);
    }

    public function export(Request $request): StreamedResponse
    {
        $invoices = $this->billing->all($this->filters($request));
        $selectedCutoff = $request->string('cutoff')->toString();

        $customer = $request->filled('customer_id') && $invoices->isNotEmpty()
            ? ($request->input('customer_id') === 'unassigned' ? 'unassigned' : Str::slug($invoices->first()->counterparty())).'-'
            : '';
        $filename = sprintf('invoices-%s%s.csv', $customer, now()->format('Y-m-d'));

        $includeSafeexpress = $request->filled('customer_id') && $invoices->first()?->customer?->isSafeexpress();

        return response()->streamDownload(function () use ($invoices, $selectedCutoff, $includeSafeexpress): void {
            $out = fopen('php://output', 'wb');

            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Number', 'Direction', 'Status', 'Customer', 'Trip',
                'Issued', 'Due', 'Currency',
                'Net', 'VAT', 'Total', 'Withholding', 'Due to us', 'Paid', 'Balance',
                'VAT treatment', 'Paid on',
                'Cutoff start', 'Cutoff end', 'Billing from', 'Billing through', 'Recommended payment date', 'Trip billing status',
                'KFuel remarks',
                ...($includeSafeexpress ? ['Dispatch slip number', 'Number of drops', 'Extra drop fee',
                    'Stripping boxes', 'Stripping rate per box', 'Stripping fee'] : []),
            ]);

            foreach ($invoices as $invoice) {
                $cutoff = BillingCutoff::forInvoice($invoice);
                if ($selectedCutoff !== '' && $selectedCutoff !== ($cutoff['start'] ?? 'none')) {
                    continue;
                }

                $invoice = $this->charges->preview($invoice);
                fputcsv($out, [
                    $invoice->number,
                    $invoice->direction->value,
                    $invoice->status->value,
                    $invoice->counterparty(),
                    $invoice->trip?->reference,
                    $invoice->issued_at?->toDateString(),
                    $invoice->due_at?->toDateString(),
                    $invoice->currency,
                    $this->pesos($invoice->net_amount_cents),
                    $this->pesos($invoice->vat_cents),
                    $this->pesos($invoice->amount_cents),
                    $this->pesos($invoice->withholding_cents),
                    $this->pesos($invoice->dueCents()),
                    $this->pesos($invoice->paidCents()),
                    $this->pesos($invoice->balanceCents()),
                    $invoice->vat_treatment?->value,
                    $invoice->paid_at?->toDateString(),
                    $cutoff['start'] ?? null,
                    $cutoff['end'] ?? null,
                    $cutoff['billing_from'] ?? null,
                    $cutoff['billing_to'] ?? null,
                    $cutoff['payment_target'] ?? null,
                    $invoice->tripBillingStatus(),
                    $invoice->trip?->deliveryLog?->fuel_paid_by_owner ? 'Paid by owner' : '',
                    ...($includeSafeexpress ? [
                        $this->slipForCsv($invoice->trip?->deliveryLog?->dispatch_slip_number),
                        $invoice->drop_charge['count'] ?? null,
                        $this->pesos($invoice->drop_charge['charge_cents'] ?? 0),
                        $invoice->stripping_charge['boxes'] ?? null,
                        $invoice->stripping_charge === null ? null : $this->pesos($invoice->stripping_charge['rate_cents']),
                        $this->pesos($invoice->stripping_charge['charge_cents'] ?? 0),
                    ] : []),
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function slipForCsv(?string $number): ?string
    {
        return $number !== null && preg_match('/^[=+@-]/', $number) ? "'".$number : $number;
    }

    private function pesos(?int $cents): string
    {
        return number_format(((int) $cents) / 100, 2, '.', '');
    }

    public function awaitingDelivery(Request $request): JsonResponse
    {
        $data = $request->validate(['customer_id' => ['sometimes', 'required', 'ulid']]);
        $trips = Trip::query()
            ->with('customer:id,name')
            ->whereNotNull('customer_id')
            ->when(isset($data['customer_id']), fn ($query) => $query->where('customer_id', $data['customer_id']))
            ->whereNull('billed_at')
            ->whereIn('status', [
                StatusValue::Scheduled, StatusValue::Assigned, StatusValue::InTransit,
                StatusValue::Pending, StatusValue::Overdue,
            ])
            ->where(fn ($query) => $query->whereNull('booking_source')->orWhere('booking_source', BookingSource::CargoRush))
            ->whereDoesntHave('invoice', fn ($query) => $query
                ->where('direction', InvoiceDirection::Receivable)->where('status', '!=', StatusValue::Cancelled))
            ->orderByDesc('scheduled_at')->orderByDesc('id')
            ->paginate($this->perPage($request), [
                'id', 'reference', 'customer_id', 'origin', 'destination', 'scheduled_at', 'status', 'price_cents', 'currency',
            ]);

        $rows = $trips->getCollection()->map(static fn (Trip $trip): array => [
            ...$trip->only(['id', 'reference', 'customer_id', 'origin', 'destination', 'scheduled_at', 'status', 'price_cents', 'currency']),
            'customer' => $trip->customer?->name ?? 'Unknown',
            'scheduled_cutoff' => $trip->scheduled_at ? BillingCutoff::forCustomer($trip->scheduled_at, $trip->customer) : null,
        ]);

        return $this->payload($rows->all(), [
            'page' => $trips->currentPage(), 'per_page' => $trips->perPage(), 'total' => $trips->total(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->billing->paginate($this->filters($request), $this->perPage($request));

        $page->through($this->charges->preview(...));

        return $this->collection(InvoiceResource::collection($page), $page);
    }

    public function show(Invoice $invoice): JsonResponse
    {
        return $this->item(new InvoiceResource($this->charges->preview($invoice)));
    }

    public function store(InvoiceRequest $request): JsonResponse
    {
        return $this->item(new InvoiceResource($this->billing->create($request->toData())), status: 201);
    }

    public function update(InvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        return $this->item(new InvoiceResource($this->billing->update($invoice, $request->toData())));
    }

    public function destroy(Invoice $invoice): JsonResponse
    {
        $this->billing->delete($invoice);

        return $this->noContent();
    }

    public function settle(Request $request, Invoice $invoice): JsonResponse
    {
        $details = $request->validate([
            ...($invoice->direction === InvoiceDirection::Payable && strtoupper($invoice->currency) === 'PHP'
                ? CashFlowFunds::paymentRules() : []),
            'paid_on' => ['sometimes', 'date'],
            'method' => ['sometimes', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->item(new InvoiceResource(
            $this->billing->settle($invoice, $details, $request->user()?->getAuthIdentifier()),
        ));
    }

    public function updateTripBilling(Request $request, BillingSheet $sheet): JsonResponse|Response
    {
        $data = $request->validate([
            'invoice_ids' => ['required', 'array', 'list'],
            'invoice_ids.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'action' => ['required', 'in:billed,paid'],
            'download_sheet' => ['sometimes', 'boolean', 'prohibited_unless:action,billed'],
            'billing_numbers' => [Rule::requiredIf($request->boolean('download_sheet')), 'array', 'prohibited_unless:action,billed'],
            'billing_numbers.*' => ['required', 'string', 'regex:/\A[0-9]{1,9}\z/'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['required_if:action,paid', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $update = fn () => $this->billing->updateTripBilling(
            $data['invoice_ids'],
            $data['action'],
            Arr::only($data, ['paid_on', 'method', 'reference']),
            $request->user()?->getAuthIdentifier(),
            $data['billing_numbers'] ?? null,
        );

        if ($data['download_sheet'] ?? false) {
            return DB::transaction(fn () => $sheet->download($update()), 3);
        }

        $update();

        return $this->noContent();
    }

    public function revertCutoff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'string', 'max:26'],
            'cutoff' => ['required', 'date_format:Y-m-d'],
            'invoice_ids' => ['required', 'array', 'list'],
            'invoice_ids.*' => ['required', 'ulid', 'distinct'],
        ]);
        $cutoff = BillingCutoff::forAccount($data['cutoff'], $data['customer_id'] ?? null);
        abort_unless($cutoff['start'] === $data['cutoff'], 422, 'Select a billing cutoff.');
        $this->billing->revertCutoff($cutoff, $data['customer_id'] === 'unassigned' ? null : $data['customer_id'], $data['invoice_ids']);

        return $this->noContent();
    }

    public function totals(): JsonResponse
    {
        return $this->payload($this->billing->totals());
    }

    public function aging(Request $request): JsonResponse
    {
        $direction = $request->string('direction')->toString() === InvoiceDirection::Payable->value
            ? InvoiceDirection::Payable
            : InvoiceDirection::Receivable;

        return $this->payload($this->billing->aging($direction));
    }
}
