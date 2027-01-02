<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Resources;

use App\Domain\Delivery\Models\DeliveryFuelEntry;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin DeliveryFuelEntry */
class DeliveryFuelEntryResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filled_on' => $this->filled_on?->toDateString(),
            'litres' => $this->litres,
            'amount_cents' => $this->amount_cents,
            'paid_by_owner' => (bool) $this->paid_by_owner,
            'recorded_as_expense' => $this->kind === DeliveryFuelEntry::EXPENSE,
            'payment_source_id' => $this->payment_source_id,
            'payment_source_label' => $this->paymentSource?->label(),
            'receipt_no' => $this->receipt_no,
            'note' => $this->note,
        ];
    }
}
