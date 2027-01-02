<?php

declare(strict_types=1);

namespace App\Domain\Finance\Resources;

use App\Domain\Finance\Models\Expense;
use App\Domain\Shared\Enums\PaySchedule;
use App\Domain\Shared\Http\Resources\ApiResource;
use App\Domain\Tenancy\Support\RateBook;
use Illuminate\Http\Request;

/** @mixin Expense */
class ExpenseResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'archive_version' => $this->resource->archiveVersion(),
            'category_id' => $this->category_id,
            'category_name' => $this->category?->name,
            'category_key' => $this->category?->key,
            'category_icon' => $this->category?->icon,
            'truck_id' => $this->truck_id,
            'truck_label' => $this->truck?->label,

            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'payment_source_id' => $this->payment_source_id,
            'cash_flow_payment_source' => $this->cash_flow_payment_source,
            'budget_subcategory' => $this->budget_subcategory,
            'cash_flow_payment_id' => $this->cash_flow_payment_id,
            'is_credit_card_charge' => (bool) $this->is_credit_card_charge,
            'credit_card_label' => $this->resource->creditCardLabel(),
            'payment_source_label' => $this->resource->paidWith(),
            'payment_source_kind' => $this->is_credit_card_charge ? 'credit_card' : $this->paymentSource?->kind->value,
            'pay_schedule' => ($this->pay_schedule ?? PaySchedule::OnReceipt)->value,
            'pay_schedule_label' => $this->is_credit_card_charge ? 'Credit card' : ($this->pay_schedule ?? PaySchedule::OnReceipt)->label(),
            'trip_id' => $this->trip_id,
            'trip_reference' => $this->trip_id === null ? null : $this->trip?->reference,
            'asset_id' => $this->asset_id,
            'asset_tag' => $this->asset_id === null ? null : $this->asset?->tag,
            'asset_name' => $this->asset_id === null ? null : $this->asset?->name,
            'vehicle_id' => $this->vehicle_id,
            'driver_id' => $this->driver_id,
            'driver_name' => $this->driver?->name,
            'ledger_entry_id' => $this->ledger_entry_id,
            'date' => $this->date?->toDateString(),
            'scheduled_due_on' => $this->scheduled_due_on?->toDateString(),
            'amount_cents' => $this->amount_cents,
            'currency' => $this->currency,
            'is_vatable' => (bool) $this->is_vatable,
            'vat_cents' => $this->vatCents(app(RateBook::class)->vatRateBp()),
            'payee' => $this->payee,
            'reference' => $this->reference,
            'note' => $this->note,
            'status' => $this->status->value,

            ...$this->stamps(),
        ];
    }
}
