<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AuthService;
use App\Domain\Identity\Services\PasswordService;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trucker\Models\Trucker;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OwnerAccounts
{
    public const DEFAULT_PASSWORD = 'Cargorush@2026';

    public function __construct(private readonly AuthService $auth, private readonly PasswordService $passwords) {}

    public function register(array $details): Trucker
    {
        return $this->claimUsername($details['name'], function (string $username, string $email) use ($details): Trucker {
            $user = $this->createLogin($details['name'], $username, $email);

            return Trucker::create([
                ...$details, 'user_id' => $user->id,
                'status' => StatusValue::Active, 'is_online' => false,
            ])->setRelation('user', $user);
        });
    }

    public function backfill(Trucker $record, #[\SensitiveParameter] string $temporaryPassword = self::DEFAULT_PASSWORD): ?User
    {
        return $this->claimUsername($record->name, function (string $username, string $email) use ($record, $temporaryPassword): ?User {
            $owner = Trucker::query()->where('company_id', $record->company_id)
                ->whereKey($record->id)->lockForUpdate()->first();
            if (! $owner?->isVetted()) {
                return null;
            }

            if ($owner->user_id === null) {
                $user = $this->createLogin($owner->name, $username, $email, $owner->company_id, $temporaryPassword);
                $owner->update(['user_id' => $user->id]);

                return $user;
            }

            $user = User::query()->where('company_id', $owner->company_id)->where('role', Role::Trucker)
                ->whereKey($owner->user_id)->lockForUpdate()->first();
            if ($user === null || $user->username !== null || $user->trucker?->id !== $owner->id) {
                return null;
            }

            $user->forceFill(['username' => $username])->save();

            return $user;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(string, string): T  $claim
     * @return T
     */
    private function claimUsername(string $name, Closure $claim): mixed
    {
        $base = $this->usernameBase($name);

        for ($number = 1; ; $number++) {
            $username = $number === 1 ? $base : $base.$number;
            $email = $username.User::INTERNAL_OWNER_EMAIL_SUFFIX;
            $taken = User::acrossCompanies()->where('username', $username)->orWhere('email', $email);
            if ($taken->exists()) {
                continue;
            }

            try {
                return DB::transaction(fn () => $claim($username, $email), 3);
            } catch (UniqueConstraintViolationException $exception) {
                // Another registration may have claimed the username after our read.
                if (! $taken->exists()) {
                    throw $exception;
                }
            }
        }
    }

    private function createLogin(
        string $name, string $username, string $email, ?string $companyId = null,
        #[\SensitiveParameter] string $temporaryPassword = self::DEFAULT_PASSWORD,
    ): User
    {
        $user = new User([
            'name' => $name, 'email' => $email,
            'password' => $temporaryPassword, 'role' => Role::Trucker,
        ]);
        $user->forceFill(['company_id' => $companyId, 'username' => $username, 'must_change_password' => true])->save();

        return $user;
    }

    /** Returns null when the credentials are valid and a new password is required. */
    public function signIn(array $data, Request $request): ?string
    {
        $column = str_contains($data['login'], '@') ? 'email' : 'username';
        $login = $column === 'username' ? Str::lower($data['login']) : $data['login'];

        return DB::transaction(function () use ($data, $request, $login, $column): ?string {
            $user = User::query()->where('role', Role::Trucker)->where($column, $login)->lockForUpdate()->first();
            $current = $user?->must_change_password ? ($data['current_password'] ?? $data['password']) : $data['password'];
            if ($user === null || ! Hash::check($current, $user->password)) {
                throw ValidationException::withMessages(['login' => ['These credentials do not match our records.']]);
            }

            $owner = $user->trucker;
            abort_unless($owner?->isVetted() && $owner->company_id === $user->company_id, 403,
                'This login needs an active truck owner account.');

            if ($user->must_change_password) {
                if (! isset($data['current_password'])) {
                    return null;
                }

                $this->passwords->change($user, $current, $data['password']);
            }

            return $this->auth->startSession($user, $data['device_name'], $request);
        }, 3);
    }

    private function usernameBase(string $fullName): string
    {
        $name = Str::lower(Str::ascii(Str::squish($fullName)));
        $parts = array_values(array_filter(array_map(
            static fn (string $word): string => preg_replace('/[^a-z0-9]/', '', $word),
            explode(' ', $name),
        ), static fn (string $word): bool => $word !== ''));

        if (count($parts) > 2 && in_array(end($parts), ['jr', 'sr', 'ii', 'iii', 'iv'], true)) {
            array_pop($parts);
        }

        $surname = array_pop($parts) ?? 'owner';
        while (count($parts) > 1 && in_array(end($parts), ['de', 'del', 'dela', 'la', 'las', 'los', 'san', 'santa', 'van', 'von'], true)) {
            $surname = array_pop($parts).$surname;
        }

        $initial = $parts === [] ? '' : $parts[0][0];

        return substr($initial.$surname, 0, 54);
    }
}
