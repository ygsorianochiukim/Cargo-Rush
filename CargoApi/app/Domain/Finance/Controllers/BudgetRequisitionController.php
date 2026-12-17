<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Dashboard\Services\CashFlowFunds;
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
        $attributes = $this->attributes($request);
        abort_if(isset($attributes['transfer_destination']) && ! BudgetRequisition::canManageFunds($request->user()), 403);
        $requisition = BudgetRequisition::query()->create([...$attributes, 'requested_by' => $request->user()->id]);

        return $this->item(new BudgetRequisitionResource($requisition->refresh()->load('requester:id,name')), status: 201);
    }

    public function reapply(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        abort_unless($requisition->requested_by === $request->user()->id, 403);
        abort_if($requisition->transfer_destination !== null && ! BudgetRequisition::canManageFunds($request->user()), 403);
        $attributes = $this->attributes($request, $requisition);
        $new = DB::transaction(function () use ($requisition, $attributes): BudgetRequisition {
            $original = BudgetRequisition::query()->lockForUpdate()->findOrFail($requisition->id);
            abort_unless($original->status === BudgetRequisition::DECLINED && ! $original->resubmission()->exists(), 409,
                'Only a rejected request without a resubmission can be reapplied.');

            $new = new BudgetRequisition([
                ...$attributes,
                'requested_by' => $original->requested_by,
                'transfer_destination' => $original->transfer_destination,
            ]);
            $new->forceFill(['reapplied_from_id' => $original->id])->saveOrFail();

            return $new->refresh()->load('requester:id,name');
        }, 3);

        return $this->item(new BudgetRequisitionResource($new), status: 201);
    }

    public function disburse(Request $request, BudgetRequisition $requisition, CashFlowBankAccount $accounts, CashFlowFunds $funds): JsonResponse
    {
        abort_unless($requisition->canHandleDisbursement($request->user()), 403);
        $input = $request->validate([
            'payment_reference' => ['required', 'string', 'max:120'],
            'funding_source' => ['required', Rule::in(BudgetRequisition::FUNDING_SOURCES)],
        ]);

        return $this->finishDisbursement($requisition, function (BudgetRequisition $locked) use ($input, $accounts, $funds, $request): array {
            $actor = $request->user()->id;
            $reserved = in_array($locked->funding_source, BudgetRequisition::APPROVAL_FUNDING_SOURCES, true);
            $fundingSource = $reserved ? $locked->funding_source : $input['funding_source'];
            abort_if(! $reserved && $fundingSource === BudgetRequisition::CASH_ON_HAND, 422,
                'Cash on hand is available for requests funded at approval.');
            $paymentSourceId = null;
            if ($fundingSource === BudgetRequisition::BANK) {
                $paymentSourceId = $accounts->recordBudgetWithdrawal($locked->company_id, $locked->id, $locked->amount_cents, $actor);
            } elseif ($fundingSource === BudgetRequisition::SAVINGS && ! $reserved) {
                $funds->post($locked->company_id, 'budget_disbursement', $locked->id, [
                    'savings_balance_cents' => -$locked->amount_cents,
                ], $actor);
            } elseif ($reserved) {
                $changes = $fundingSource === BudgetRequisition::CASH_ON_HAND
                    ? ['cash_on_hand_cents' => -$locked->amount_cents]
                    : [];
                $funds->post($locked->company_id, 'budget_paid', $locked->id, $changes, $actor, $locked->amount_cents);
            }

            return [
                ...$input,
                'funding_source' => $fundingSource,
                'payment_source_id' => $paymentSourceId,
                'disbursed_by' => $actor,
                'disbursed_on' => now(BillingCutoff::TIMEZONE)->toDateString(),
                'disbursed_at' => now(),
            ];
        });
    }

    public function cancelDisbursement(Request $request, BudgetRequisition $requisition, CashFlowFunds $funds): JsonResponse
    {
        abort_unless($requisition->canHandleDisbursement($request->user()), 403);

        return $this->finishDisbursement($requisition, function (BudgetRequisition $locked) use ($request, $funds): array {
            if (in_array($locked->funding_source, BudgetRequisition::APPROVAL_FUNDING_SOURCES, true)) {
                $funds->reverse($locked->company_id, 'budget_approval', $locked->id, $request->user()->id);
            }

            return ['disbursement_cancelled_at' => now()];
        });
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

    private function attributes(Request $request, ?BudgetRequisition $original = null): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'purpose' => ['required', 'string', 'max:2000'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'needed_on' => ['nullable', 'date_format:Y-m-d'],
            'transfer_destination' => $original === null
                ? ['nullable', Rule::in(array_keys(CashFlowFunds::TRANSFER_DESTINATIONS))]
                : ['prohibited'],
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
