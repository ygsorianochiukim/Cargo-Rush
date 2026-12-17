<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Dashboard\Models\SharePurchase;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Dashboard\Services\ShareRegisterService;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SharePurchaseController extends ApiController
{
    public function __construct(
        private readonly ShareRegisterService $register,
        private readonly ShareholderResolutions $resolutions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = Company::findOrFail($user->company_id);
        $purchases = $this->visibleTo($user)->latest('created_at')->orderByDesc('id')
            ->paginate($this->perPage($request, 10));

        return $this->payload([
            'availability' => $this->register->availability($company),
            'purchases' => $purchases->through($this->purchase(...))->items(),
            'page' => $purchases->currentPage(),
            'total' => $purchases->total(),
            'per_page' => $purchases->perPage(),
        ]);
    }

    public function updateOffer(Request $request): JsonResponse
    {
        $input = $request->validate([
            'authorized_shares' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'unit_price_cents' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ]);

        return DB::transaction(function () use ($request, $input): JsonResponse {
            $company = Company::query()->lockForUpdate()->findOrFail($request->user()->company_id);
            $issued = $this->register->availability($company)['issued_shares'];
            abort_if((int) $input['authorized_shares'] < $issued, 422,
                'Authorized shares cannot be fewer than the shares already issued.');

            $offer = array_map(intval(...), $input);
            if ($company->share_offer != $offer) {
                $company->forceFill(['share_offer' => $offer])->save();
                $this->resolutions->publish($request->user(), 'share_offer', 'Share offer updated');
            }

            return $this->payload($this->register->availability($company));
        }, 3);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'shares' => ['required', 'integer', 'min:1', 'max:1000000'],
            'unit_price_cents' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'request_key' => ['required', 'uuid'],
        ]);
        $user = $request->user();

        return DB::transaction(function () use ($user, $input): JsonResponse {
            $company = Company::query()->lockForUpdate()->findOrFail($user->company_id);
            $previous = SharePurchase::query()->where('company_id', $company->id)
                ->where('buyer_id', $user->id)->where('request_key', $input['request_key'])->first();

            if ($previous !== null) {
                abort_unless($previous->shares === (int) $input['shares']
                    && $previous->unit_price_cents === (int) $input['unit_price_cents'], 409,
                    'This request was already used for a different purchase.');

                return $this->payload($this->purchase($previous));
            }

            $offer = $this->register->availability($company);
            abort_unless($offer['unit_price_cents'] !== null, 422, 'Shares are not available for purchase yet.');
            abort_unless($offer['unit_price_cents'] === (int) $input['unit_price_cents'], 409,
                'The share price changed. Refresh and review the new price.');
            abort_if((int) $input['shares'] > $offer['available_shares'], 409,
                'There are fewer shares available than requested.');

            $purchase = SharePurchase::create([
                ...$input,
                'buyer_id' => $user->id,
                'buyer_name' => $user->name,
                'company_name' => $company->name,
            ]);

            return $this->payload($this->purchase($purchase))->setStatusCode(201);
        }, 3);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'status' => ['required', Rule::in([SharePurchase::COMPLETED, SharePurchase::REJECTED])],
            'payment_reference' => ['required_if:status,completed', 'prohibited_if:status,rejected', 'string', 'max:100'],
            'received_cents' => ['required_if:status,completed', 'prohibited_if:status,rejected', 'integer', 'min:1', 'max:1000000000000000'],
        ]);
        $user = $request->user();

        return DB::transaction(function () use ($user, $id, $input): JsonResponse {
            $company = Company::query()->lockForUpdate()->findOrFail($user->company_id);
            $purchase = SharePurchase::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
            $completed = $input['status'] === SharePurchase::COMPLETED;
            $reference = $completed ? strtoupper(trim($input['payment_reference'])) : null;

            if ($completed) {
                abort_unless((int) $input['received_cents'] === $purchase->shares * $purchase->unit_price_cents,
                    422, 'The amount received must match the purchase total.');
            }

            if ($purchase->status === $input['status'] && $purchase->payment_reference === $reference) {
                return $this->payload($this->purchase($purchase));
            }

            abort_unless($purchase->status === SharePurchase::PENDING, 409, 'This purchase has already been decided.');
            if ($completed) {
                abort_if($purchase->shares > $this->register->availability($company)['available_shares'], 409,
                    'There are no longer enough shares to complete this purchase.');
                abort_if(SharePurchase::query()->where('company_id', $company->id)->where('payment_reference', $reference)->exists(),
                    422, 'This payment reference is already recorded.');
            }

            $purchase->update([
                'status' => $input['status'],
                'payment_reference' => $reference,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);
            if ($completed) {
                $this->resolutions->publish($user, 'share_purchase', 'New shares issued');
            }

            return $this->payload($this->purchase($purchase));
        }, 3);
    }

    public function certificate(Request $request, string $id): JsonResponse
    {
        $purchase = $this->visibleTo($request->user())->where('status', SharePurchase::COMPLETED)->findOrFail($id);

        return $this->payload($this->purchase($purchase));
    }

    private function visibleTo(User $user): Builder
    {
        return SharePurchase::query()->where('company_id', $user->company_id)
            ->when(! $user->hasPermission('company.manage'), fn (Builder $query) => $query->where('buyer_id', $user->id));
    }

    private function purchase(SharePurchase $purchase): array
    {
        return [
            'id' => $purchase->id,
            'buyer_name' => $purchase->buyer_name,
            'company_name' => $purchase->company_name,
            'shares' => $purchase->shares,
            'unit_price_cents' => $purchase->unit_price_cents,
            'total_cents' => $purchase->shares * $purchase->unit_price_cents,
            'status' => $purchase->status,
            'payment_reference' => $purchase->payment_reference,
            'requested_at' => $purchase->created_at->toIso8601String(),
            'decided_at' => $purchase->decided_at?->toIso8601String(),
            'certificate_number' => $purchase->status === SharePurchase::COMPLETED ? 'SC-'.Str::upper($purchase->id) : null,
        ];
    }
}
