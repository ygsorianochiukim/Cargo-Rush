<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Finance\Resources\BudgetRequisitionResource;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BudgetRequisitionController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        return $this->list($request, BudgetRequisition::query()->where('requested_by', $request->user()->id));
    }

    public function approvals(Request $request): JsonResponse
    {
        return $this->list($request, BudgetRequisition::query());
    }

    public function store(Request $request): JsonResponse
    {
        $attributes = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'string', 'max:2000'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'needed_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $requisition = BudgetRequisition::query()->create([...$attributes, 'requested_by' => $request->user()->id]);

        return $this->item(new BudgetRequisitionResource($requisition->refresh()->load('requester:id,name')), status: 201);
    }

    public function decide(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        $reviewer = $request->user();
        $decision = $request->validate([
            'status' => ['required', Rule::in([BudgetRequisition::APPROVED, BudgetRequisition::DECLINED])],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_unless($requisition->allowsDecisionBy($reviewer, $decision['status']), 403, 'Another approver must decide your budget request.');

        $updated = BudgetRequisition::query()->whereKey($requisition->id)->where('status', BudgetRequisition::PENDING)
            ->update([
                'status' => $decision['status'],
                'decision_note' => $decision['note'] ?? null,
                'decided_by' => $reviewer->id,
                'decided_at' => now(),
            ]);

        abort_unless($updated === 1, 409, 'This budget request has already been decided.');

        return $this->item(new BudgetRequisitionResource($requisition->refresh()->load(['requester:id,name', 'reviewer:id,name'])));
    }

    /** @param Builder<BudgetRequisition> $query */
    private function list(Request $request, Builder $query): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([
                BudgetRequisition::PENDING, BudgetRequisition::APPROVED, BudgetRequisition::DECLINED,
            ])],
        ]);

        $page = $query->with(['requester:id,name', 'reviewer:id,name'])
            ->when(isset($filters['status']), fn (Builder $rows) => $rows->where('status', $filters['status']))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->collection(BudgetRequisitionResource::collection($page), $page);
    }
}
