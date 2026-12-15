<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Resources;

use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin StoreCredit */
class StoreCreditResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'sign' => $this->kind->sign(),
            'amount_cents' => $this->amount_cents,
            'signed_cents' => $this->signedCents(),
            'description' => $this->description,
            'outlet' => $this->outlet,
            'charged_on' => $this->charged_on?->toDateString(),
            'pay_run_line_id' => $this->pay_run_line_id,
            'mart_loan_transition_id' => $this->mart_loan_transition_id,
            'from_payroll' => $this->isFromPayroll(),
            'from_emart' => $this->emart_checkout_key !== null,
            'emart_receipt' => $this->emart_receipt,
            'recorded_by' => $this->recordedBy?->name,
            'notes' => $this->notes,

            ...$this->stamps(),
        ];
    }
}
