<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordService
{
    public function sendResetLink(string $email): void
    {
        if (Str::endsWith(Str::lower($email), [User::INTERNAL_OWNER_EMAIL_SUFFIX, User::INTERNAL_DRIVER_EMAIL_SUFFIX])) {
            return;
        }

        Password::broker()->sendResetLink(['email' => $email]);
    }

    /** @throws ValidationException */
    public function reset(string $email, string $token, string $password): void
    {
        $status = Password::broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $password],
            function (User $user) use ($password): void {
                abort_if($user->must_change_password, 403, 'Contact the office for a new temporary password.');
                $this->rejectEmployeeDefault($user, $password);
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['This reset link is no longer valid. Ask for a new one.'],
            ]);
        }
    }

    /** @throws ValidationException */
    public function change(User $user, string $current, string $password): void
    {
        abort_if($user->must_change_password && $user->systemRole() !== Role::Trucker, 403, 'Complete password setup at sign-in.');
        if (! Hash::check($current, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['That is not your current password.'],
            ]);
        }

        $this->rejectEmployeeDefault($user, $password);
        $user->forceFill([
            'password' => $password,
            'remember_token' => Str::random(60),
            'must_change_password' => false,
        ])->save();
    }

    private function rejectEmployeeDefault(User $user, #[\SensitiveParameter] string $password): void
    {
        if (in_array($password, [config('cargo.hr.default_password'), config('cargo.hr.legacy_password')], true)
            && $user->employee()->exists()) {
            throw ValidationException::withMessages(['password' => 'Choose a personal password different from the employee default.']);
        }
    }
}
