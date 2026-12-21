<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Controllers;

use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Trucker\Services\OwnerTrips;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class OwnerPortalController extends ApiController
{
    public function __construct(private readonly OwnerTrips $trips) {}

    public function trips(Request $request, OwnerPayablesService $payables): JsonResponse
    {
        $owner = $this->owner($request);
        $filters = $request->validate([
            'view' => ['sometimes', 'in:today,upcoming,history'],
            'cutoff' => ['required_with:cutoff_end', 'date_format:Y-m-d'],
            'cutoff_end' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:cutoff'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $view = $filters['view'] ?? 'today';
        $today = now(OwnerTrips::TIMEZONE)->startOfDay();
        $now = now();
        $start = $today->copy()->utc();
        $tomorrow = $today->copy()->addDay()->utc();
        $query = $this->trips->forOwner($owner);
        $cutoff = null;

        if ($view === 'history') {
            $anchor = Carbon::parse($filters['cutoff'] ?? $today->toDateString())->startOfDay();
            abort_if($anchor->toDateString() > $today->toDateString(), 422, 'Choose a current or past cutoff.');
            abort_if($anchor->toDateString() < OwnerPayablesService::FIRST_PORTAL_CUTOFF, 404, 'Owner billing cutoff not found.');
            $period = $payables->calendar()->between($anchor, $anchor)[0];
            if (isset($filters['cutoff_end']) && ($period->start->toDateString() !== $filters['cutoff']
                || $period->end->toDateString() !== $filters['cutoff_end'])) {
                $end = Carbon::parse($filters['cutoff_end']);
                $exists = $anchor->diffInDays($end) <= 31 && WalletEntry::query()
                    ->forCutoff($owner->id, $filters['cutoff'], $filters['cutoff_end'])
                    ->whereIn('kind', [WalletEntryKind::Payout, WalletEntryKind::Adjustment])->exists();
                abort_unless($exists, 404, 'Owner billing cutoff not found.');
                $period = PayPeriod::between($anchor, $end, 0, 3);
            }
            $startDate = $period->start->toDateString();
            $endDate = $period->end->toDateString();
            $cutoff = [
                'start' => $startDate,
                'end' => $endDate,
                'previous' => $startDate > OwnerPayablesService::FIRST_PORTAL_CUTOFF
                    ? $period->start->copy()->subDay()->toDateString() : null,
                'next' => $endDate < $today->toDateString()
                    ? $period->end->copy()->addDay()->toDateString() : null,
            ];
            $query = $this->trips->completedIn($owner, $period);
        } elseif ($view === 'upcoming') {
            $this->trips->scheduled($query)->where('scheduled_at', '>=', $tomorrow)
                ->orderBy('scheduled_at')->orderBy('id');
        } else {
            $query->where(fn (Builder $day) => $day
                ->where(fn (Builder $scheduled) => $scheduled->where('scheduled_at', '>=', $start)->where('scheduled_at', '<', $tomorrow))
                ->orWhereHas('deliveryLog', fn (Builder $log) => $log->where('delivered_at', '>=', $start)->where('delivered_at', '<', $tomorrow))
                ->orWhere(fn (Builder $active) => $active->whereIn('status', [StatusValue::InTransit, StatusValue::Overdue])
                    ->where(fn (Builder $departures) => $departures->whereNull('scheduled_at')->orWhere('scheduled_at', '<', $tomorrow))))
                ->orderByRaw('CASE WHEN scheduled_at IS NULL THEN 1 ELSE 0 END')->orderBy('scheduled_at')->orderBy('id');
        }

        $page = $this->trips->withTrucks($query)->with('deliveryLog:id,trip_id,delivered_at')->simplePaginate($this->perPage($request));

        return $this->payload([
            'trips' => $page->getCollection()->map(fn (Trip $trip): array => $this->trips->row($trip, $now))->all(),
            'today' => $today->toDateString(),
            'cutoff' => $cutoff,
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function gps(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $units = $this->trips->withTrucks($this->trips->forOwner($owner))
            ->whereIn('status', [StatusValue::InTransit, StatusValue::Overdue])
            ->with('latestPing')->orderByDesc('scheduled_at')->orderBy('id')->simplePaginate($this->perPage($request));

        return $this->payload([
            'units' => $units->getCollection()->map(fn (Trip $trip): array => [
                'id' => $trip->id,
                'reference' => $trip->reference,
                'plate' => $this->trips->plate($trip),
                'origin' => $trip->origin,
                'destination' => $trip->destination,
                'position' => $trip->latestPing === null ? null : [
                    'location' => $trip->latestPing->location,
                    'lat' => $trip->latestPing->lat,
                    'lng' => $trip->latestPing->lng,
                    'speed_kph' => $trip->latestPing->speed_kph,
                    'recorded_at' => $trip->latestPing->recorded_at->toISOString(),
                ],
            ])->all(),
            'next_page' => $units->hasMorePages() ? $units->currentPage() + 1 : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pushDevice(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $active = DB::table('owner_push_devices')->where('access_token_id', $this->deviceSession($request)->id)
            ->where('trucker_id', $owner->id)->whereNotNull('expo_token')->exists();

        return $this->payload(['enabled' => $active])->header('Cache-Control', 'private, no-store');
    }

    public function savePushDevice(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $session = $this->deviceSession($request);
        $data = $request->validate([
            'token' => ['present', 'nullable', 'string', 'max:255', 'regex:/\A(?:Expo|Exponent)PushToken\[[A-Za-z0-9_-]+\]\z/'],
        ]);

        DB::transaction(function () use ($owner, $session, $data): void {
            $locked = PersonalAccessToken::query()->whereKey($session->id)->lockForUpdate()->first();
            abort_if($locked === null, 401);
            if ($data['token'] === null) {
                DB::table('owner_push_devices')->where('access_token_id', $session->id)->update(['expo_token' => null]);

                return;
            }

            // A phone can move to a different login. Keep one recipient per Expo token.
            DB::table('owner_push_devices')->where('expo_token', $data['token'])
                ->where('access_token_id', '!=', $session->id)->update(['expo_token' => null]);
            DB::table('owner_push_devices')->upsert([
                'access_token_id' => $session->id,
                'trucker_id' => $owner->id,
                'expo_token' => $data['token'],
            ], ['access_token_id'], ['trucker_id', 'expo_token']);
        }, 3);

        return $this->noContent();
    }

    private function owner(Request $request): Trucker
    {
        $owner = $request->user()->trucker;
        abort_unless($owner?->isVetted(), 403, 'This login needs an active truck owner account.');

        return $owner;
    }

    private function deviceSession(Request $request): PersonalAccessToken
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 403, 'Sign in to Cargo Rush Owners on this device.');

        return $token;
    }
}
