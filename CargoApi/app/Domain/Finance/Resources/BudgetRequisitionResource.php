<?php

declare(strict_types=1);

namespace App\Domain\Finance\Resources;

use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Identity\Models\Permission;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin BudgetRequisition */
class BudgetRequisitionResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $pending = $this->status === BudgetRequisition::PENDING;
        $canApprove = $pending && $actor !== null && $this->allowsDecisionBy($actor, BudgetRequisition::APPROVED);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'purpose' => $this->purpose,
            'amount_cents' => $this->amount_cents,
            'transfer_destination' => $this->transfer_destination,
            'needed_on' => $this->needed_on?->toDateString(),
            'status' => $this->status,
            'requested_by' => $this->requested_by,
            'requester_name' => $this->requester?->name,
            'reviewer_name' => $this->reviewer?->name,
            'decided_at' => $this->iso($this->decided_at),
            'decision_note' => $this->decision_note,
            'discord_posted' => $this->discord_message_id !== null,
            'reapplied_from_id' => $this->reapplied_from_id,
            'can_reapply' => $this->status === BudgetRequisition::DECLINED && $actor !== null
                && $this->requested_by === $actor->id && ! $this->resubmission_exists
                && ($this->transfer_destination === null || BudgetRequisition::canManageFunds($actor)),
            'disbursed_at' => $this->iso($this->disbursed_at),
            'disbursement_cancelled_at' => $this->iso($this->disbursement_cancelled_at),
            'funding_source' => $this->funding_source,
            'payment_reference' => $this->payment_reference,
            'can_disburse' => $this->status === BudgetRequisition::APPROVED && $this->disbursed_at === null
                && $this->disbursement_cancelled_at === null && $actor !== null && $this->canHandleDisbursement($actor),
            'can_approve' => $canApprove,
            'can_decline' => $pending && $actor !== null && $this->allowsDecisionBy($actor, BudgetRequisition::DECLINED),
            'can_link_employee' => $pending && ! $canApprove && $actor !== null && $this->requested_by === $actor->id
                && $actor->systemRole() === Role::Administrator && $actor->hasPermission(Permission::BUDGET_APPROVE)
                && $actor->hasPermission('hr.manage') && $actor->employee === null,
            ...$this->stamps(),
        ];
    }
}
