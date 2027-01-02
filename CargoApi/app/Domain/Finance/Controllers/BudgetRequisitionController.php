<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Finance\Resources\BudgetRequisitionResource;
use App\Domain\Finance\Services\BudgetCategories;
use App\Domain\Payroll\Models\PayrollFundRequest;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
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
        $pending = $request->integer('page', 1) === 1 && in_array($request->input('status'), [null, 'pending'], true)
            ? PayrollFundRequest::pendingForReview($request->user()) : [];

        return $this->list($request, BudgetRequisition::query(), ['pending_payroll_requests' => $pending]);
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

    public function receive(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        $this->recordReceipt($request, $requisition, false);

        return $this->noContent();
    }

    public function receiptReference(Request $request, BudgetRequisition $requisition): JsonResponse
    {
        $this->recordReceipt($request, $requisition, true);

        return $this->noContent();
    }

    private function recordReceipt(Request $request, BudgetRequisition $requisition, bool $addReference): void
    {
        abort_unless($requisition->requested_by === $request->user()->id && $requisition->transfer_destination === null, 403);
        $pending = BudgetRequisition::query()->whereKey($requisition->id)->where('status', BudgetRequisition::APPROVED)
            ->whereNull('disbursed_at')->whereNull('disbursement_cancelled_at');
        if ($addReference) {
            $input = $request->validate(['payment_reference' => ['required', 'string', 'max:120']]);
            $updated = $pending->whereNotNull('received_at')->whereNull('payment_reference')->update($input);
        } else {
            $updated = $pending->whereNull('received_at')->update(['received_at' => now(), 'received_by' => $request->user()->id]);
        }
        abort_unless($updated === 1, 409, 'Refresh the request to see its current receipt status.');
    }

    private function attributes(Request $request, ?BudgetRequisition $original = null): array
    {
        $input = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'budget_subcategory' => ['required', 'string', 'max:60'],
            'purpose' => ['required', 'string', 'max:2000'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'needed_on' => ['nullable', 'date_format:Y-m-d'],
            'transfer_destination' => $original === null
                ? ['nullable', Rule::in(array_keys(CashFlowFunds::TRANSFER_DESTINATIONS))]
                : ['prohibited'],
        ]);
        $destination = $original?->transfer_destination ?? $input['transfer_destination'] ?? BudgetRequisition::CASH_ON_HAND;
        $company = Company::query()->findOrFail($request->user()->company_id);
        if ($destination === 'coop') {
            $input['budget_subcategory'] = CashFlowFunds::COOP_CATEGORY;
        } else {
            BudgetCategories::check($company, $destination, $input['budget_subcategory']);
        }

        return $input;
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
    private function list(Request $request, Builder $query, array $meta = []): JsonResponse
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

        return $this->collection(BudgetRequisitionResource::collection($page), $page, $meta);
    }
}
