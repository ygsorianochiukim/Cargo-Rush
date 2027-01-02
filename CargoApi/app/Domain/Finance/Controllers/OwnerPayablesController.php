<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Finance\Requests\OwnerCutoffSettleRequest;
use App\Domain\Finance\Services\OwnerBillingStatement;
use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Resources\WalletEntryResource;
use App\Domain\Trucker\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

class OwnerPayablesController extends ApiController
{
    public function __construct(private readonly OwnerPayablesService $owners) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'trucker' => ['sometimes', 'string', 'max:26'],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : now();
        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : $to->copy()->startOfMonth()->subMonthsNoOverflow(2);

        return $this->payload($this->owners->statement($from, $to, $validated['trucker'] ?? null));
    }

    public function history(Request $request, Trucker $trucker): JsonResponse
    {
        return $this->payload($this->owners->history($trucker, $this->perPage($request, 100)));
    }

    public function myStatement(Request $request): JsonResponse
    {
        $owner = $this->signedInOwner($request);
        $user = $request->user();
        $to = now();
        $from = $to->copy()->startOfMonth()->subMonthsNoOverflow(2)->max(Carbon::parse(OwnerPayablesService::FIRST_PORTAL_CUTOFF));
        $statement = $this->owners->statement($from, $to, $owner->getKey());
        $account = $statement['owners'][0] ?? null;
        $cutoffs = collect($account['cutoffs'] ?? [])->where('start', '>=', OwnerPayablesService::FIRST_PORTAL_CUTOFF)->values();

        return $this->payload([
            'name' => $owner->business_name ?: $owner->name,
            'company' => $user->company?->name,
            'email' => str_ends_with($user->email, User::INTERNAL_OWNER_EMAIL_SUFFIX) ? null : $user->email,
            'username' => $user->username,
            'currency' => (string) config('cargo.currency', 'PHP'),
            'from' => $statement['from'],
            'to' => $statement['to'],
            'trucks' => $account['trucks'] ?? [],
            'unpaid_cents' => $cutoffs->where('state', OwnerPayablesService::UNPAID)->sum(fn (array $cutoff): int => max(0, $cutoff['net_cents'])),
            'cutoffs' => array_map(static fn (array $cutoff): array => [
                'start' => $cutoff['start'],
                'end' => $cutoff['end'],
                'due_on' => $cutoff['due_on'],
                'state' => $cutoff['state'],
                'runs_count' => $cutoff['runs_count'],
                'share_cents' => $cutoff['share_cents'],
                'costs_cents' => $cutoff['costs_cents'],
                'fuel_cents' => $cutoff['fuel_cents'],
                'fuel_charges' => collect($cutoff['costs'])->where('kind', OwnerPayablesService::FUEL)
                    ->map(static fn (array $charge): array => [
                        'on' => $charge['on'], 'plate' => $charge['plate'], 'receipt_no' => $charge['receipt_no'],
                        'litres' => $charge['litres'], 'cents' => $charge['cents'],
                        'source' => match ($charge['source']) {
                            'fill' => 'Fuel Expense', 'ledger' => 'Truck sheet', default => $charge['label'],
                        },
                    ])->values()->all(),
                'net_cents' => $cutoff['net_cents'],
            ], $cutoffs->all()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function myStatementPdf(Request $request, OwnerBillingStatement $pdf): Response
    {
        return $this->statementPdf($request, $this->signedInOwner($request), $pdf)->header('Cache-Control', 'private, no-store');
    }

    public function statementPdf(Request $request, Trucker $trucker, OwnerBillingStatement $pdf): Response
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $start = Carbon::parse($dates['from']);
        $end = Carbon::parse($dates['to']);
        abort_if($start->diffInDays($end) > 31, 422, 'Select one owner billing cutoff.');

        $owner = $this->owners->statement($start, $end, $trucker->getKey())['owners'][0] ?? null;
        $cutoff = collect($owner['cutoffs'] ?? [])->first(fn (array $period): bool => $period['start'] === $dates['from']
            && $period['end'] === $dates['to']);
        abort_if($cutoff === null, 404, 'Owner billing cutoff not found.');

        return $pdf->download($owner, $cutoff);
    }

    public function settle(OwnerCutoffSettleRequest $request, Trucker $trucker): JsonResponse
    {
        $data = $request->validated();

        $entry = $this->owners->settle(
            owner: $trucker,
            start: Carbon::parse((string) $data['start']),
            end: Carbon::parse((string) $data['end']),
            reference: $data['reference'] ?? null,
            note: $data['note'] ?? null,
            recordedBy: (int) $request->user()->getAuthIdentifier(),
            occurredOn: isset($data['occurred_on']) ? Carbon::parse((string) $data['occurred_on']) : null,
            method: $data['method'] ?? WalletService::DEFAULT_METHOD,
            cleared: (bool) ($data['cleared'] ?? false),
            fundingSource: $data['funding_source'] ?? null,
            subcategory: $data['budget_subcategory'] ?? null,
        );

        return (new WalletEntryResource($entry->load('trip')))
            ->response()
            ->setStatusCode(201);
    }

    private function signedInOwner(Request $request): Trucker
    {
        $owner = $request->user()->trucker;
        abort_unless($owner?->isVetted(), 403, 'This login needs an active truck owner account.');

        return $owner;
    }
}
