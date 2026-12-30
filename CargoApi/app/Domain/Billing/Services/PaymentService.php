<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Support\RateBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(private readonly RateBook $rates, private readonly CashFlowFunds $funds, private readonly SafeexpressCharges $charges) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{invoice_id: string, amount_cents: int}>  $allocations
     *
     * @throws ValidationException
     */
    public function record(array $attributes, array $allocations, ?int $userId = null, ?string $fundingSource = null, ?string $subcategory = null): Payment
    {
        return DB::transaction(function () use ($attributes, $allocations, $userId, $fundingSource, $subcategory): Payment {
            $payment = Payment::create([...$attributes, 'recorded_by' => $userId]);

            foreach ($allocations as $allocation) {
                $invoice = Invoice::findOrFail($allocation['invoice_id']);
                if ($fundingSource !== null && ($invoice->direction !== InvoiceDirection::Payable || strtoupper($invoice->currency) !== 'PHP')) {
                    throw ValidationException::withMessages(['funding_source' => 'Cash Flow accounts can pay supplier bills in PHP.']);
                }
                $this->allocate(
                    $payment,
                    $invoice,
                    (int) $allocation['amount_cents'],
                );
            }

            $payment->refresh();
            $supplierPayment = $payment->direction === InvoiceDirection::Payable && strtoupper($payment->currency) === 'PHP';
            if ($fundingSource !== null && ! $supplierPayment) {
                throw ValidationException::withMessages(['funding_source' => 'Cash Flow accounts can pay supplier bills in PHP.']);
            }
            if ($supplierPayment) {
                $this->funds->payFrom($payment->company_id, 'supplier_payment', $payment->id, $fundingSource, $payment->amount_cents, $userId, $subcategory);
            }
            if ($payment->direction === InvoiceDirection::Receivable && strtoupper($payment->currency) === 'PHP') {
                $this->funds->post($payment->company_id, 'billing_receipt', $payment->id, [
                    'savings_balance_cents' => $payment->amount_cents,
                ], $userId);
            }

            return $payment;
        }, 3);
    }

    /** @throws ValidationException */
    public function settle(Invoice $invoice, array $attributes = [], ?int $userId = null): Payment
    {
        return DB::transaction(function () use ($invoice, $attributes, $userId): Payment {
            $invoice = $this->lock($invoice);
            $this->finalizeTripVat($invoice);
            $balance = $invoice->balanceCents();

            if ($balance <= 0) {
                throw ValidationException::withMessages([
                    'invoice' => ["{$invoice->number} is already settled."],
                ]);
            }

            return $this->recordFor($invoice, $balance, $attributes, $userId);
        }, 3);
    }

    /** @param array<string, mixed> $attributes */
    private function recordFor(Invoice $invoice, int $balance, array $attributes, ?int $userId): Payment
    {
        return $this->record(
            [
                'customer_id' => $invoice->customer_id,
                'direction' => $invoice->direction->value,
                'amount_cents' => $balance,
                'currency' => $invoice->currency,
                'paid_on' => $attributes['paid_on'] ?? now(BillingCutoff::TIMEZONE)->toDateString(),
                'method' => $attributes['method'] ?? 'bank_transfer',
                'reference' => $attributes['reference'] ?? null,
                'notes' => $attributes['notes'] ?? null,
            ],
            [['invoice_id' => $invoice->id, 'amount_cents' => $balance]],
            $userId,
            $attributes['funding_source'] ?? null,
            $attributes['budget_subcategory'] ?? null,
        );
    }

    /** @throws ValidationException */
    public function allocate(Payment $payment, Invoice $invoice, int $amountCents): PaymentAllocation
    {
        return DB::transaction(fn (): PaymentAllocation => $this->allocateLocked(
            $this->lock($payment),
            $this->lock($invoice),
            $amountCents,
        ));
    }

    /**
     * @template T of Invoice|Payment
     *
     * @param  T  $model
     * @return T
     */
    private function lock(Invoice|Payment $model): Invoice|Payment
    {
        return $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @throws ValidationException */
    private function allocateLocked(Payment $payment, Invoice $invoice, int $amountCents): PaymentAllocation
    {
        if ($amountCents <= 0) {
            throw ValidationException::withMessages([
                'allocations' => ['An allocation has to be for more than nothing.'],
            ]);
        }

        if ($payment->direction !== $invoice->direction || strtoupper($payment->currency) !== strtoupper($invoice->currency)) {
            throw ValidationException::withMessages(['allocations' => 'The payment must match the invoice direction and currency.']);
        }

        if ($invoice->status === StatusValue::Cancelled) {
            throw ValidationException::withMessages([
                'allocations' => ["{$invoice->number} is cancelled, so nothing is owed on it."],
            ]);
        }

        $this->finalizeTripVat($invoice);

        $existing = PaymentAllocation::query()
            ->where('payment_id', $payment->id)
            ->where('invoice_id', $invoice->id)
            ->first();

        $alreadyHere = $existing?->amount_cents ?? 0;

        $spare = $payment->unallocatedCents() + $alreadyHere;

        if ($amountCents > $spare) {
            throw ValidationException::withMessages([
                'allocations' => [sprintf(
                    'That is more than the payment has left to apply (%s).',
                    number_format($spare / 100, 2),
                )],
            ]);
        }

        if ($amountCents > $invoice->balanceCents() + $alreadyHere) {
            throw ValidationException::withMessages([
                'allocations' => [sprintf(
                    '%s only has %s outstanding.',
                    $invoice->number,
                    number_format(($invoice->balanceCents() + $alreadyHere) / 100, 2),
                )],
            ]);
        }

        $allocation = PaymentAllocation::updateOrCreate(
            ['payment_id' => $payment->id, 'invoice_id' => $invoice->id],
            ['amount_cents' => $amountCents],
        );

        $this->refreshInvoice($invoice);

        return $allocation;
    }

    private function finalizeTripVat(Invoice $invoice): void
    {
        $this->charges->apply($invoice);
        if ($invoice->isDirty(SafeexpressCharges::SNAPSHOTS)) {
            $invoice->save();
        }

        if ($invoice->tripBillingStatus() !== 'pending' || $this->rates->pricesIncludeVat()
            || (int) $invoice->vat_cents !== 0 || (int) $invoice->vat_rate_bp <= 0) {
            return;
        }

        $net = (int) $invoice->net_amount_cents;
        $vat = TaxService::roundDiv($net * (int) $invoice->vat_rate_bp, 10_000);
        if ($vat > 0) {
            $invoice->forceFill(['vat_cents' => $vat, 'amount_cents' => $net + $vat])->save();
        }
    }

    public function delete(Payment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $payment = $this->lock($payment);
            $invoices = $payment->invoices()->get();

            $payment->allocations()->delete();
            $payment->delete();

            foreach ($invoices as $invoice) {
                $this->refreshInvoice($invoice->fresh());
            }

            $this->funds->reverse($payment->company_id, 'billing_receipt', $payment->id, null);
            if ($payment->direction === InvoiceDirection::Payable) {
                $this->funds->reverse($payment->company_id, 'supplier_payment', $payment->id, null);
            }
        }, 3);
    }

    public function refreshInvoice(Invoice $invoice): Invoice
    {
        if ($invoice->status === StatusValue::Cancelled) {
            return $invoice;
        }

        unset($invoice->allocations_sum_amount_cents);
        $invoice->load('allocations');

        $status = $invoice->statusFromPayments();

        $invoice->update([
            'status' => $status->value,
            'paid_at' => $status === StatusValue::Paid
                ? ($invoice->payments()->max('paid_on') ?? now()->toDateString())
                : null,
        ]);

        return $invoice->refresh();
    }
}
