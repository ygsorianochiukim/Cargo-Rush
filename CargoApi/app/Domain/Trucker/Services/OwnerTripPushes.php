<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Services;

use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OwnerTripPushes
{
    private const EXPO_URL = 'https://exp.host/--/api/v2/push/send';

    public function __construct(private readonly Tenant $tenant, private readonly OwnerTrips $trips) {}

    public function sendDue(): void
    {
        $now = now();
        DB::table('owner_trip_pushes')->where('scheduled_at', '<', $now->copy()->subDays(7))->delete();

        foreach (Company::query()->active()->lazyById() as $company) {
            $this->tenant->use($company, function () use ($now): void {
                $owners = Trucker::query()->where('status', StatusValue::Active)
                    ->whereIn('id', DB::table('owner_push_devices')->whereNotNull('expo_token')->select('trucker_id'))
                    ->whereNotNull('user_id')->with('user')->lazyById();

                foreach ($owners as $owner) {
                    if ($owner->user?->hasPermission('partner.view')) {
                        $this->sendForOwner($owner, $now);
                    }
                }
            });
        }
    }

    private function sendForOwner(Trucker $owner, Carbon $now): void
    {
        $expiration = (int) config('sanctum.expiration');
        $devices = DB::table('owner_push_devices as devices')
            ->join('personal_access_tokens as sessions', 'sessions.id', '=', 'devices.access_token_id')
            ->where('devices.trucker_id', $owner->id)->whereNotNull('devices.expo_token')
            ->where('sessions.tokenable_id', $owner->user_id)
            ->where('sessions.tokenable_type', $owner->user->getMorphClass())
            ->where(fn ($query) => $query->whereNull('sessions.expires_at')->orWhere('sessions.expires_at', '>', $now))
            ->when($expiration > 0, fn ($query) => $query->where('sessions.created_at', '>', $now->copy()->subMinutes($expiration)))
            ->get(['devices.access_token_id', 'devices.expo_token']);

        if ($devices->isEmpty()) {
            return;
        }

        $trips = $this->trips->scheduled($this->trips->forOwner($owner))
            ->where('scheduled_at', '>', $now)
            ->where('scheduled_at', '<=', $now->copy()->addMinutes(OwnerTrips::REMINDER_MINUTES))
            ->lazyById();

        foreach ($trips as $trip) {
            foreach ($devices as $device) {
                $this->send($device, $trip);
            }
        }
    }

    private function send(object $device, Trip $trip): void
    {
        $key = [
            'access_token_id' => $device->access_token_id,
            'trip_id' => $trip->id,
            'scheduled_at' => $trip->scheduled_at->utc()->toDateTimeString(),
        ];
        $registration = DB::table('owner_push_devices')->where('access_token_id', $device->access_token_id)
            ->where('expo_token', $device->expo_token);

        if ($trip->scheduled_at->lte(now()) || DB::table('owner_trip_pushes')->where($key)->exists() || ! $registration->exists()) {
            return;
        }

        $request = Http::acceptJson()->connectTimeout(3)->timeout(5);
        $accessToken = config('services.owner_push.access_token');
        if (filled($accessToken)) {
            $request->withToken($accessToken);
        }

        try {
            $response = $request->post(self::EXPO_URL, [
                'to' => $device->expo_token,
                'title' => 'Upcoming Cargo Rush trip',
                'body' => 'A trip is scheduled to start soon. Open Trips to see the details.',
                'data' => ['screen' => 'trips', 'scheduledAt' => $trip->scheduled_at->toISOString()],
                'channelId' => 'owner-trips',
                'sound' => 'default',
                'expiration' => $trip->scheduled_at->getTimestamp(),
            ]);
        } catch (ConnectionException) {
            Log::warning('Could not reach Expo for owner trip reminders.');

            return;
        }

        if ($response->json('data.details.error') === 'DeviceNotRegistered') {
            $registration->update(['expo_token' => null]);
        } elseif ($response->successful() && $response->json('data.status') === 'ok') {
            // The session or device may have been removed during the HTTP request.
            DB::transaction(function () use ($registration, $key): void {
                if ($registration->lockForUpdate()->first() !== null) {
                    DB::table('owner_trip_pushes')->insertOrIgnore($key);
                }
            });
        } else {
            Log::warning('Expo declined an owner trip reminder.', ['http_status' => $response->status()]);
        }
    }
}
