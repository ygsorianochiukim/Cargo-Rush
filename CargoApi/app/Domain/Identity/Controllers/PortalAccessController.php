<?php

declare(strict_types=1);

namespace App\Domain\Identity\Controllers;

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class PortalAccessController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        abort_if($request->user()->currentAccessToken() instanceof PersonalAccessToken, 403);

        $accounts = User::query()->portalAccounts()->with(['employee', 'roleRecord.permissions'])
            ->orderBy('name')->orderBy('id')->get();

        return $this->payload($accounts->map($this->account(...))->all())->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $accountId): JsonResponse
    {
        abort_if($request->user()->currentAccessToken() instanceof PersonalAccessToken, 403);
        $access = $request->validate([
            'shareholders' => ['present', 'nullable', 'boolean'],
            'marketing' => ['present', 'nullable', 'boolean'],
        ]);

        $user = User::query()->portalAccounts()->findOrFail($accountId);
        $user->portal_access = array_map(static fn ($value): ?bool => $value === null ? null : (bool) $value, $access);
        $user->saveOrFail();

        return $this->payload($this->account($user))->header('Cache-Control', 'private, no-store');
    }

    private function account(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->employee?->fullName() ?: $user->name,
            'email' => $user->email,
            'role' => $user->roleLabel(),
            'access' => $user->portalAccess(),
            'overrides' => [
                'shareholders' => $user->portal_access['shareholders'] ?? null,
                'marketing' => $user->portal_access['marketing'] ?? null,
            ],
        ];
    }
}
