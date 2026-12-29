<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\DTO\CredentialsData;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Repositories\UserRepository;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Tenant $tenant,
    ) {}

    /**
     * @return array{user: User, token: string|null}
     *
     * @throws ValidationException
     */
    public function login(CredentialsData $credentials, Request $request): array
    {
        $user = $this->users->findByEmail($credentials->email);

        if ($user === null || ! Hash::check($credentials->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        return ['user' => $user, 'token' => $this->startSession($user, $credentials->device_name, $request)];
    }

    public function startSession(User $user, ?string $deviceName, Request $request): ?string
    {
        $this->enterCompany($user);
        $employee = $user->employee()->withTrashed()->first();
        if ($employee && ($employee->trashed() || ! $employee->isActive())) {
            abort(403, 'This employee account is inactive. Contact HR.');
        }
        if ($user->usesInternalDriverLogin() && $user->must_change_password && $user->temporary_password_expires_at === null) {
            abort(403, 'Ask HR to issue your first temporary password.');
        }
        if ($user->temporary_password_expires_at !== null) {
            abort_unless($user->must_change_password && $employee !== null, 403);
            if ($user->temporary_password_expires_at->isPast()) {
                throw ValidationException::withMessages(['password' => 'This temporary password expired. Ask HR for a new one.']);
            }
            if (! $request->has('new_password')) {
                throw new HttpResponseException(response()->json([
                    'code' => 'password_change_required', 'message' => 'Create a personal password to continue.',
                ], 409));
            }
            $next = $request->validate([
                'new_password' => ['required', 'string', 'min:8', 'max:72', 'confirmed', 'different:password'],
            ])['new_password'];
            if (strlen($next) > 72 || str_contains($next, "\0") || $next === config('cargo.hr.default_password')) {
                throw ValidationException::withMessages(['new_password' => 'Choose another password up to 72 bytes long.']);
            }

            DB::transaction(function () use ($user, $request, $next): void {
                $current = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless($current->must_change_password && $current->temporary_password_expires_at?->isFuture()
                    && Hash::check((string) $request->input('password'), $current->password), 422, 'Request a new temporary password from HR.');
                $current->forceFill(['password' => $next, 'must_change_password' => false, 'temporary_password_expires_at' => null])->saveOrFail();
                $current->tokens()->delete();
                $user->refresh();
            });
        }

        return $this->establish($user, $deviceName, $request);
    }

    /** @throws ValidationException */
    private function enterCompany(User $user): void
    {
        $company = $user->company;

        if ($company === null && $user->awaitingCarrier()) {
            $this->tenant->nobody();

            return;
        }

        if ($company === null) {
            throw ValidationException::withMessages([
                'email' => ['This account is not attached to a company. Ask an administrator to reattach it.'],
            ]);
        }

        if (! $company->isActive()) {
            throw ValidationException::withMessages([
                'email' => [sprintf('%s is suspended. Contact support to reactivate the account.', $company->name)],
            ]);
        }

        $this->tenant->set($company);
    }

    /**
     * @throws ValidationException
     */
    public function establish(User $user, ?string $deviceName, Request $request): ?string
    {
        abort_if($user->must_change_password, 403, 'Change your temporary password in the Cargo Rush Owners app.');

        if ($deviceName !== null && $deviceName !== '') {
            $user->tokens()->where('name', $deviceName)->delete();

            return $user->createToken($deviceName, $user->permissions())->plainTextToken;
        }

        if (! $request->hasSession()) {
            throw ValidationException::withMessages([
                'device_name' => [
                    'This origin cannot use cookie authentication. Send a device_name to '
                    .'receive a token, or add this host to SANCTUM_STATEFUL_DOMAINS.',
                ],
            ]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return null;
    }

    public function logout(Request $request): void
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return;
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /** @throws AuthenticationException */
    public function requireUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
