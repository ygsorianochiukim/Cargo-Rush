<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Resources;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin DeliveryLog */
class DeliveryLogResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        $date = $this->delivered_at ?? $this->trip?->scheduled_at;
        $safeexpress = $this->trip?->customer?->isSafeexpress() === true;

        return [
            'id' => $this->id,
            'trip_id' => $this->trip_id,
            'reference' => $this->trip?->reference,
            'customer' => $this->trip?->customer?->name,
            'dispatch_slip_number' => $this->when($safeexpress, $this->dispatch_slip_number),
            'demurrage_minutes' => $this->when($safeexpress, $this->demurrage_minutes),
            'drop_count' => $this->when($safeexpress, $this->drop_count),
            'stripping_box_count' => $this->when($safeexpress, $this->stripping_box_count),
            'stripping_rate_cents' => $this->when($safeexpress, $this->stripping_rate_cents),
            'destination' => $this->trip?->destination,
            'driver_name' => $this->trip?->driver?->name,
            'helper_names' => $this->trip?->helpers->pluck('name')->all() ?? [],
            'delivered_at' => $this->iso($this->delivered_at),
            'billing_cutoff' => $date === null ? null : BillingCutoff::forCustomer($date, $this->trip?->customer),
            'pod_ref' => $this->pod_ref,
            'pod_image_url' => $this->podImageUrl(),
            'receiver_name' => $this->receiver_name,
            'end_odometer_km' => $this->trip?->end_odometer_km,
            'end_odometer_from_photo' => $this->trip?->end_odometer_photo_path !== null,
            'fuel_litres' => $this->fuel_litres,
            'toll_cents' => $this->trip?->toll_cents,
            'toll_receipt_no' => $this->trip?->toll_receipt_no,
            'fuel_cost_cents' => $this->fuel_cost_cents,
            'fuel_paid_by_owner' => (bool) $this->fuel_paid_by_owner,
            'payment_source_id' => $this->payment_source_id,
            'payment_source_label' => $this->paymentSource?->label(),
            'currency' => $this->trip?->currency,
            'status' => $this->status->value,

            ...$this->stamps(),
        ];
    }
}
