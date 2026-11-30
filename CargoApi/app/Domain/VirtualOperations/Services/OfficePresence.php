<?php

declare(strict_types=1);

namespace App\Domain\VirtualOperations\Services;

use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

class OfficePresence
{
    private const LIFETIME = 120;

    public function sessionKey(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            return 'token-'.$token->getKey();
        }

        return $request->hasSession() ? hash('sha256', $request->session()->getId()) : null;
    }

    public function report(User $user, string $session, string $tab, array $activity): void
    {
        $key = $this->key($user->company_id, $user->id);

        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $session, $tab, $activity): void {
            $state = $this->state($key);
            if (isset($state['signed_out'][$session])) {
                return;
            }

            $id = $session.':'.$tab;
            $now = now();
            $changed = ($state['tabs'][$id]['activity'] ?? null) === $activity
                ? $state['tabs'][$id]['changed_at']
                : $now->getPreciseTimestamp();

            $state['tabs'][$id] = [
                'activity' => $activity,
                'changed_at' => $changed,
                'expires_at' => $now->getTimestamp() + self::LIFETIME,
            ];

            Cache::put($key, $state, self::LIFETIME);
        });
    }

    public function signOut(User $user, string $session): void
    {
        $key = $this->key($user->company_id, $user->id);

        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $session): void {
            $state = $this->state($key);
            // A check-in already authenticated by the server can finish after logout.
            $state['signed_out'][$session] = now()->getTimestamp() + self::LIFETIME;
            $state['tabs'] = array_filter(
                $state['tabs'],
                fn (string $id): bool => ! str_starts_with($id, $session.':'),
                ARRAY_FILTER_USE_KEY,
            );

            Cache::put($key, $state, self::LIFETIME);
        });
    }

    /** @return array<int, array{page: string, task: string|null, tab_status: string}> */
    public function forUsers(string $company, array $users): array
    {
        $keys = [];
        foreach ($users as $user) {
            $keys[$this->key($company, $user)] = $user;
        }

        $online = [];
        foreach (Cache::many(array_keys($keys)) as $key => $state) {
            $preferred = null;
            foreach ($this->freshTabs($state['tabs'] ?? []) as $tab) {
                if ($preferred === null || $this->priority($tab) > $this->priority($preferred)) {
                    $preferred = $tab;
                }
            }
            if ($preferred !== null) {
                $online[$keys[$key]] = $preferred['activity'];
            }
        }

        return $online;
    }

    private function key(string $company, int $user): string
    {
        return 'office-presence:'.$company.':'.$user;
    }

    private function state(string $key): array
    {
        $state = Cache::get($key, []);
        $now = now()->getTimestamp();

        return [
            'tabs' => $this->freshTabs($state['tabs'] ?? []),
            'signed_out' => array_filter($state['signed_out'] ?? [], fn (int $expires): bool => $expires > $now),
        ];
    }

    private function freshTabs(array $tabs): array
    {
        $now = now()->getTimestamp();

        return array_filter($tabs, fn (array $tab): bool => $tab['expires_at'] > $now);
    }

    private function priority(array $tab): array
    {
        return [$tab['activity']['tab_status'] === 'active', $tab['changed_at']];
    }
}
