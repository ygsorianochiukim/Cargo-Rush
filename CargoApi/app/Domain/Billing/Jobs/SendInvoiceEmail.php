<?php

declare(strict_types=1);

namespace App\Domain\Billing\Jobs;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\InvoiceEmailDelivery;
use App\Domain\Billing\Services\BillingSheet;
use App\Domain\Billing\Services\InvoiceEmailService;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Printing\Support\Format;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Throwable;

class SendInvoiceEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    // A second POST could send an extra copy if the first response was lost.
    public int $tries = 1;

    private bool $useApprovedRecipient = false;

    public function __construct(public readonly string $companyId, public readonly string $deliveryId, bool $useApprovedRecipient = false)
    {
        $this->useApprovedRecipient = $useApprovedRecipient;
    }

    public function handle(Tenant $tenant, BillingSheet $sheet): void
    {
        $tenant->use($this->companyId, function () use ($sheet): void {
            $record = InvoiceEmailDelivery::query()->find($this->deliveryId);
            if ($record === null || $record->status !== 'queued' || ! $record->newQuery()->whereKey($record->id)
                ->where('status', 'queued')->update(['status' => 'sending', 'attempted_at' => now()])) {
                return;
            }

            $cc = $record->document['cc'] ?? [];
            $ids = $record->invoiceIds();
            $invoices = Invoice::query()->with('customer')->whereKey($ids)->orderBy('id')->get();
            if ($invoices->count() !== count($ids) || ! $invoices->every(fn (Invoice $invoice): bool => $record->matchesInvoice($invoice)
                && InvoiceEmailService::cc($invoice, $record->recipient_email) === $cc
                && ($this->useApprovedRecipient || InvoiceEmailService::recipient($invoice) === $record->recipient_email))) {
                $this->finish($record, 'skipped', 'The invoice or its recipient changed before sending.');

                return;
            }

            $document = $record->document ?? [];
            try {
                $html = $document['billing_sheet_html'] ?? $sheet->html($invoices);
                $pdf = $sheet->document($html)->output();
            } catch (Throwable $exception) {
                $this->finish($record, 'failed', 'Could not generate the billing sheet PDF.');
                report($exception);

                return;
            }

            $request = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(25)
                ->withHeaders(['Idempotency-Key' => $record->id]);
            if ($token = config('services.invoice_email.webhook_token')) {
                $request->withToken($token);
            }

            $first = $invoices->first();
            $cutoff = $document['billing_cutoff'] ?? BillingCutoff::forInvoice($first);
            $customer = ($document['customer_name'] ?? $first->counterparty()) ?: 'there';
            $period = $cutoff ? Format::date($cutoff['start']).' to '.Format::date($cutoff['end']) : null;
            $numbers = $record->invoice_numbers ?? [$record->invoice_number];
            $grouped = count($ids) > 1;
            $subject = $grouped ? "Billing sheet for {$customer} - {$period}" : "Billing sheet for invoice {$record->invoice_number}";
            $filename = $grouped ? 'billing-sheet-'.$cutoff['start'].'-'.$cutoff['end'].'.pdf' : 'billing-sheet-'.$record->invoice_number.'.pdf';
            $description = $grouped ? 'invoices '.implode(', ', $numbers) : "invoice {$record->invoice_number}";
            if ($record->billing_number !== null) {
                $description = "invoice {$record->billing_number}";
                $subject = "Billing sheet for {$description}";
                $filename = 'billing-sheet-'.$record->billing_number.'.pdf';
            }
            $message = "Hello {$customer},\n\nPlease find the billing sheet for {$description} attached."
                .($period ? "\n\nBilling cutoff: {$period}." : '')
                ."\n\nThank you,\n{$record->sender_name}";

            try {
                $response = $request->post(config('services.invoice_email.webhook_url'), [
                    'event' => 'invoice.billed', 'delivery_id' => $record->id,
                    'invoice_id' => $record->invoice_id, 'invoice_number' => $record->billing_number ?? $record->invoice_number,
                    'billing_number' => $record->billing_number,
                    'invoice_ids' => $ids, 'invoice_numbers' => $numbers,
                    'to' => $record->recipient_email, 'from' => $record->sender_email, 'from_name' => $record->sender_name,
                    'cc' => $cc,
                    'subject' => $subject,
                    'message' => $message,
                    'billing_cutoff' => $cutoff,
                    'attachment' => [
                        'filename' => $filename, 'mime_type' => 'application/pdf', 'base64' => base64_encode($pdf),
                    ],
                ]);
            } catch (Throwable) {
                $this->finish($record, 'unconfirmed', 'No webhook response was received. Check the n8n execution before resending.');

                return;
            }

            [$status, $detail] = match (true) {
                $response->serverError() => ['unconfirmed', 'The workflow returned a server error. Check the n8n execution.'],
                $response->notFound() => ['failed', 'The webhook URL returned 404. Check the published n8n workflow and its production POST URL.'],
                ! $response->successful() => ['failed', 'The webhook rejected the request.'],
                $response->json('status') === 'failed' => ['failed', 'The workflow reported an email send failure.'],
                $response->json('status') === 'sent' => ['sent', 'The workflow confirmed it sent the email.'],
                default => ['forwarded', 'The webhook accepted the request. Email send was not confirmed.'],
            };
            $this->finish($record, $status, $detail, $response->status());
        });
    }

    public function failed(?Throwable $exception): void
    {
        app(Tenant::class)->use($this->companyId, function (): void {
            $record = InvoiceEmailDelivery::query()->find($this->deliveryId);
            if ($record?->status === 'sending') {
                $this->finish($record, 'unconfirmed', 'The queue worker stopped before the result was recorded.');
            } elseif ($record?->status === 'queued') {
                $this->finish($record, 'failed', 'The queue worker could not start the email job.');
            }
        });
    }

    private function finish(InvoiceEmailDelivery $record, string $status, string $detail, ?int $httpStatus = null): void
    {
        $record->update(['status' => $status, 'detail' => $detail, 'http_status' => $httpStatus, 'document' => null]);
    }
}
