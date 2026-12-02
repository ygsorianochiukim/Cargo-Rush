<?php

declare(strict_types=1);

namespace App\Domain\Identity\Controllers;

use App\Domain\Identity\Repositories\UserRepository;
use App\Domain\Identity\Resources\MeResource;
use App\Domain\Identity\Services\AuthService;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DriverLoginController extends ApiController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuthService $auth,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(config('cargo.internal_driver_sign_in') === true, 403, 'Internal driver sign-in is unavailable.');

        $credentials = $request->validate([
            'contact' => ['required', 'string', 'max:40', 'regex:/^\+?(?:[ ().-]*[0-9]){7,15}[ ().-]*$/D'],
            'name' => ['required', 'string', 'max:160'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $user = $this->users->findDriverByContactAndName($credentials['contact'], $credentials['name']);
        if ($user === null || ! $user->company?->isActive()) {
            throw ValidationException::withMessages([
                'contact' => ['The contact number and name do not match an available driver account.'],
            ]);
        }

        $token = $this->auth->startSession($user, $credentials['device_name'], $request);

        return $this->item(new MeResource($user), ['token' => $token, 'token_type' => 'Bearer'], 201);
    }
}
