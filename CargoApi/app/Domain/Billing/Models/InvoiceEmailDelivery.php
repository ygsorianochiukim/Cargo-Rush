<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class InvoiceEmailDelivery extends Model
{
    use BelongsToCompany, HasUlids;

    public const RETRYABLE = ['skipped', 'failed'];

    protected $fillable = [
        'invoice_id', 'customer_id', 'invoice_number', 'billing_number', 'billed_at', 'recipient_email', 'sender_email',
        'sender_name', 'status', 'detail', 'http_status', 'triggered_by', 'attempted_at', 'document', 'invoice_ids', 'invoice_numbers',
    ];

    protected $visible = [
        'id', 'invoice_id', 'invoice_number', 'billing_number', 'recipient_email', 'sender_email', 'sender_name',
        'status', 'detail', 'http_status', 'triggered_by', 'billed_at', 'attempted_at', 'created_at', 'updated_at', 'invoice_ids', 'invoice_numbers',
    ];

    protected function casts(): array
    {
        return ['billed_at' => 'datetime', 'attempted_at' => 'datetime', 'document' => 'array', 'invoice_ids' => 'array', 'invoice_numbers' => 'array'];
    }

    /** @return list<string> */
    public function invoiceIds(): array
    {
        return $this->invoice_ids ?? [$this->invoice_id];
    }

    public function canRetry(): bool
    {
        return in_array($this->status, self::RETRYABLE, true) && ! self::query()->where('id', '>', $this->id)
            ->where(function (Builder $query): void {
                $query->whereIn('invoice_id', $this->invoiceIds());
                foreach ($this->invoiceIds() as $id) {
                    $query->orWhereLike('invoice_ids', '%"'.$id.'"%');
                }
            })->exists();
    }

    public function matchesInvoice(Invoice $invoice): bool
    {
        return in_array($invoice->tripBillingStatus(), ['billed', 'paid'], true)
            && $invoice->billed_at?->eq($this->billed_at)
            && $invoice->billing_number === $this->billing_number
            && $invoice->customer_id === $this->customer_id;
    }
}
