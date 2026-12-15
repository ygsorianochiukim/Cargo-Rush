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
            'needed_on' => $this->needed_on?->toDateString(),
            'status' => $this->status,
            'requested_by' => $this->requested_by,
            'requester_name' => $this->requester?->name,
            'reviewer_name' => $this->reviewer?->name,
            'decided_at' => $this->iso($this->decided_at),
            'decision_note' => $this->decision_note,
            'can_approve' => $canApprove,
            'can_decline' => $pending && $actor !== null && $this->allowsDecisionBy($actor, BudgetRequisition::DECLINED),
            'can_link_employee' => $pending && ! $canApprove && $actor !== null && $this->requested_by === $actor->id
                && $actor->systemRole() === Role::Administrator && $actor->hasPermission(Permission::BUDGET_APPROVE)
                && $actor->hasPermission('hr.manage') && $actor->employee === null,
            ...$this->stamps(),
        ];
    }
}
