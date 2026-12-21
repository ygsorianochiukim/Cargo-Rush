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
        abort_unless(config('cargo.internal_driver_sign_in') === true, 403, 'Driver and helper sign-in is unavailable.');

        $credentials = $request->validate([
            'contact' => ['required', 'string', 'max:40', 'regex:/^\+?(?:[ ().-]*[0-9]){7,15}[ ().-]*$/D'],
            'name' => ['required', 'string', 'max:160'],
            'device_name' => ['required', 'string', 'max:80'],
        ]);

        $user = $this->users->findDriverByContactAndName($credentials['contact'], $credentials['name']);
        if ($user === null || ! $user->company?->isActive()) {
            throw ValidationException::withMessages([
                'contact' => ['Check your registered number and full name. If both are correct, ask the office to enable contact sign-in for you.'],
            ]);
        }

        $token = $this->auth->startSession($user, $credentials['device_name'], $request);

        return $this->item(new MeResource($user), ['token' => $token, 'token_type' => 'Bearer'], 201);
    }
}
