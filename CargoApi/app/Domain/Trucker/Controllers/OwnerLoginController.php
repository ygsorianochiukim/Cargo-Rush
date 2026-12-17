<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Controllers;

use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trucker\Requests\OwnerLoginRequest;
use App\Domain\Trucker\Services\OwnerAccounts;
use Illuminate\Http\JsonResponse;

class OwnerLoginController extends ApiController
{
    public function __invoke(OwnerLoginRequest $request, OwnerAccounts $accounts): JsonResponse
    {
        $token = $accounts->signIn($request->validated(), $request);

        return ($token === null
            ? response()->json(['message' => 'Choose a new password to continue.', 'code' => 'password_change_required'], 409)
            : response()->json(['meta' => ['token' => $token, 'token_type' => 'Bearer']], 201))
            ->header('Cache-Control', 'private, no-store');
    }
}
