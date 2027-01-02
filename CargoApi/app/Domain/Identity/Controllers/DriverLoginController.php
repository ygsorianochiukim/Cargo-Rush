<?php

declare(strict_types=1);

namespace App\Domain\Identity\Controllers;

use App\Domain\Identity\Repositories\UserRepository;
use App\Domain\Identity\Resources\MeResource;
use App\Domain\Identity\Services\AuthService;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class DriverLoginController extends ApiController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuthService $auth,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(config('cargo.internal_driver_sign_in') === true, 403, 'Contact sign-in is unavailable.');

        $credentials = $request->validate([
            'contact' => ['bail', 'required', 'string', 'max:40', static function (string $attribute, string $value, \Closure $fail): void {
                if (! DriverContact::isValid($value) && ! DriverContact::isEmployeeNumber($value)) {
                    $fail('Enter your contact number or employee number, for example EMP-0001.');
                }
            }],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $user = $this->users->findByContact($credentials['contact']);
        if ($user === null || ! $user->company?->isActive()
            || ($credentials['password'] === config('cargo.hr.legacy_password')
                && $credentials['password'] !== config('cargo.hr.default_password'))
            || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'contact' => ['Check your number and password. If you share a mobile number, use your employee number.'],
            ]);
        }

        $token = $this->auth->startSession($user, $credentials['device_name'], $request);

        return $this->item(new MeResource($user), ['token' => $token, 'token_type' => 'Bearer'], 201);
    }
}
