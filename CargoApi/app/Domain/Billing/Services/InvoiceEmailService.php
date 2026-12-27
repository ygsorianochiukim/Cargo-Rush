<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Jobs\SendInvoiceEmail;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\InvoiceEmailDelivery;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class InvoiceEmailService
{
    public function __construct(
        private readonly Tenant $tenant,
        private readonly BillingSheet $sheet,
    ) {}

    public static function recipient(Invoice $invoice): ?string
    {
        $customer = $invoice->customer;
        $contact = trim((string) ($customer?->billing_email ?? $customer?->contact));

        return filter_var($contact, FILTER_VALIDATE_EMAIL) ? $contact : null;
    }

    /** @return list<string> */
    public static function cc(Invoice $invoice, ?string $recipient): array
    {
        return collect($invoice->customer?->billing_cc_emails ?? [])
            ->reject(fn (string $email): bool => strcasecmp($email, (string) $recipient) === 0)
            ->values()->all();
    }

    /** @param Collection<int, Invoice> $invoices */
    public function queueBilled(Collection $invoices, ?int $userId): void
    {
        $invoices->loadMissing(['customer', 'trip.deliveryLog']);
        foreach ($invoices->groupBy(BillingCutoff::sheetGroupKey(...)) as $group) {
            $this->queue($group, $userId);
        }
    }

    public function retry(InvoiceEmailDelivery $previous, ?int $userId, ?string $approvedRecipient = null): InvoiceEmailDelivery
    {
        abort_if($approvedRecipient !== null && ! filter_var($approvedRecipient, FILTER_VALIDATE_EMAIL), 422, 'Enter a valid recipient email address.');

        return DB::transaction(function () use ($previous, $userId, $approvedRecipient): InvoiceEmailDelivery {
            $ids = $previous->invoiceIds();
            $invoices = Invoice::query()->with(['customer', 'trip.deliveryLog'])->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($invoices->count() === count($ids) && $invoices->every($previous->matchesInvoice(...))
                && $invoices->groupBy(BillingCutoff::sheetGroupKey(...))->count() === 1, 422, 'The billed invoices changed since this email attempt.');
            abort_unless($previous->canRetry(), 409, 'This email attempt can no longer be retried. Refresh to see its latest status.');

            return $this->queue($invoices, $userId, requireAddresses: true, approvedRecipient: $approvedRecipient);
        }, 3);
    }

    /** @param Collection<int, Invoice> $invoices */
    private function queue(Collection $invoices, ?int $userId, bool $requireAddresses = false, ?string $approvedRecipient = null): InvoiceEmailDelivery
    {
        $invoice = $invoices->first();
        $company = $this->tenant->company();
        $sender = $company?->invoice_sender_email;
        $recipient = $approvedRecipient ?? self::recipient($invoice);
        $cutoff = BillingCutoff::forInvoice($invoice);
        $reason = match (true) {
            $recipient === null => 'Add a billing email in Customer Management.',
            $sender === null => 'Invoice sender is not configured in Development.',
            $cutoff === null => 'The invoice has no trip date for the billing sheet.',
            default => null,
        };
        abort_if($requireAddresses && $reason !== null, 422, $reason ?? 'Email addresses are required.');

        $delivery = InvoiceEmailDelivery::create([
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'invoice_number' => $invoice->number,
            'billing_number' => $invoice->billing_number,
            'invoice_ids' => $invoices->modelKeys(),
            'invoice_numbers' => $invoices->pluck('number')->values()->all(),
            'billed_at' => $invoice->billed_at,
            'recipient_email' => $recipient,
            'sender_email' => $sender,
            'sender_name' => $company?->invoice_sender_name ?? $company?->name,
            'status' => $reason === null ? 'queued' : 'skipped',
            'detail' => $reason,
            'triggered_by' => $userId,
            'document' => $reason === null ? [
                'cc' => self::cc($invoice, $recipient),
                'billing_sheet_html' => $this->sheet->html($invoices),
                'billing_cutoff' => $cutoff,
                'customer_name' => $invoice->counterparty(),
            ] : null,
        ]);

        if ($reason === null) {
            DB::afterCommit(static function () use ($delivery, $approvedRecipient): void {
                try {
                    Bus::dispatch(new SendInvoiceEmail($delivery->company_id, $delivery->id, $approvedRecipient !== null));
                } catch (Throwable $exception) {
                    $delivery->newQuery()->whereKey($delivery->id)->where('status', 'queued')->update([
                        'status' => 'failed', 'detail' => 'Could not queue the invoice email.', 'document' => null,
                    ]);
                    report($exception);
                }
            });
        }

        return $delivery;
    }
}
