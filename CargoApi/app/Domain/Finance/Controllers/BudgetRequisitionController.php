<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Finance\Resources\BudgetRequisitionResource;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $requisition = BudgetRequisition::query()->create([...$this->attributes($request), 'requested_by' => $request->user()->id]);

        return $this->item(new BudgetRequisitionResource($requisition->refresh()->load('requester:id,name')), status: 201);
    }

    public function reapply(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        abort_unless($requisition->requested_by === $request->user()->id, 403);
        $attributes = $this->attributes($request);
        $new = DB::transaction(function () use ($requisition, $attributes): BudgetRequisition {
            $original = BudgetRequisition::query()->lockForUpdate()->findOrFail($requisition->id);
            abort_unless($original->status === BudgetRequisition::DECLINED && ! $original->resubmission()->exists(), 409,
                'Only a rejected request without a resubmission can be reapplied.');

            $new = new BudgetRequisition([...$attributes, 'requested_by' => $original->requested_by]);
            $new->forceFill(['reapplied_from_id' => $original->id])->saveOrFail();

            return $new->refresh()->load('requester:id,name');
        }, 3);

        return $this->item(new BudgetRequisitionResource($new), status: 201);
    }

    public function disburse(Request $request, BudgetRequisition $requisition, CashFlowBankAccount $accounts): JsonResponse
    {
        abort_unless($requisition->canHandleDisbursement($request->user()), 403);
        $input = $request->validate([
            'payment_reference' => ['required', 'string', 'max:120'],
            'funding_source' => ['required', Rule::in(BudgetRequisition::FUNDING_SOURCES)],
        ]);

        return $this->finishDisbursement($requisition, function (BudgetRequisition $locked) use ($input, $accounts, $request): array {
            $paymentSourceId = $input['funding_source'] === BudgetRequisition::BANK
                ? $accounts->recordBudgetWithdrawal($locked->company_id, $locked->amount_cents)
                : null;

            return [
                ...$input,
                'payment_source_id' => $paymentSourceId,
                'disbursed_by' => $request->user()->id,
                'disbursed_on' => now(BillingCutoff::TIMEZONE)->toDateString(),
                'disbursed_at' => now(),
            ];
        });
    }

    public function cancelDisbursement(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        abort_unless($requisition->canHandleDisbursement($request->user()), 403);

        return $this->finishDisbursement($requisition, static fn (): array => ['disbursement_cancelled_at' => now()]);
    }

    private function finishDisbursement(BudgetRequisition $requisition, callable $changes): JsonResponse
    {
        $saved = DB::transaction(function () use ($requisition, $changes): BudgetRequisition {
            $locked = BudgetRequisition::query()->lockForUpdate()->findOrFail($requisition->id);
            abort_unless($locked->status === BudgetRequisition::APPROVED && $locked->disbursed_at === null
                && $locked->disbursement_cancelled_at === null, 409, 'This request has no approved disbursement pending.');
            $locked->forceFill($changes($locked))->saveOrFail();

            return $locked->load(['requester:id,name', 'reviewer:id,name']);
        }, 3);

        return $this->item(new BudgetRequisitionResource($saved));
    }

    private function attributes(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'string', 'max:2000'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'needed_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
    }

    public function decide(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        $reviewer = $request->user();
        $decision = $request->validate([
            'status' => ['required', Rule::in([BudgetRequisition::APPROVED, BudgetRequisition::DECLINED])],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->item(new BudgetRequisitionResource(
            $requisition->recordDecision($reviewer, $decision['status'], $decision['note'] ?? null),
        ));
    }

    /** @param Builder<BudgetRequisition> $query */
    private function list(Request $request, Builder $query): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([
                BudgetRequisition::PENDING, BudgetRequisition::APPROVED, BudgetRequisition::DECLINED,
            ])],
        ]);

        $page = $query->with(['requester:id,name', 'reviewer:id,name'])->withExists('resubmission')
            ->when(isset($filters['status']), fn (Builder $rows) => $rows->where('status', $filters['status']))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->collection(BudgetRequisitionResource::collection($page), $page);
    }
}
