<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Services;

use App\Domain\Assistant\Models\AssistantDiscordUser;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DiscordOfficeLink
{
    public function __construct(private readonly Tenant $tenant) {}

    public function start(string $discordId, string $tag): string
    {
        $user = AssistantDiscordUser::query()->where('discord_id', $discordId)->first();
        abort_if($user === null, 403, 'This Discord account is not approved in Cargo Rush.');

        $code = bin2hex(random_bytes(12));
        Cache::put($this->key($code), ['id' => $user->id, 'tag' => $tag], now()->addMinutes(10));

        return $code;
    }

    public function resolve(User $actor, string $code, bool $confirm): array
    {
        abort_if($actor->roleRecord?->isActive() === false, 403);
        $key = $this->key($code);
        if (! $confirm) {
            return $this->account($actor, $key);
        }

        return Cache::lock($key.':lock', 10)->block(3, function () use ($actor, $key): array {
            $account = DB::transaction(fn () => $this->account($actor, $key, true));
            Cache::forget($key);

            return $account;
        });
    }

    private function account(User $actor, string $key, bool $confirm = false): array
    {
        $proof = Cache::get($key);
        $query = AssistantDiscordUser::query();
        if ($confirm) {
            $query->lockForUpdate();
        }
        $discord = $proof === null ? null : $query->find($proof['id']);
        abort_if($discord === null, 422, 'That Discord link code is invalid or expired. Ask the bot for a new code.');
        abort_if($discord->cargo_user_id !== null && (int) $discord->cargo_user_id !== $actor->id,
            409, 'This Discord account is already linked. Unlink it from the original Cargo Rush account first.');

        if ($confirm) {
            $discord->cargoUser()->associate($actor);
            $discord->save();
        }

        return ['id' => $discord->id, 'discord_id' => $discord->discord_id, 'tag' => $proof['tag']];
    }

    private function key(string $code): string
    {
        return 'discord-office-link:'.$this->tenant->id().':'.hash('sha256', $code);
    }
}
