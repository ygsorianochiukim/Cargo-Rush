<?php

declare(strict_types=1);

namespace App\Domain\Identity\Controllers;

use App\Domain\Dashboard\Models\ShareholderDocument;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
            'coop' => ['sometimes', 'nullable', 'boolean'],
            'cash_flow_account_link' => ['sometimes', 'nullable', 'boolean'],
            'shareholder_document_upload' => ['sometimes', 'nullable', 'boolean'],
            'shareholder_document_companies' => ['sometimes', 'nullable', 'array', 'list', 'max:2'],
            'shareholder_document_companies.*' => ['required', 'distinct', Rule::in(array_keys(ShareholderDocument::COMPANIES))],
        ]);

        return $this->saveOverrides($request, $accountId, $access);
    }

    public function updateCashFlowEdit(Request $request, int $accountId): JsonResponse
    {
        abort_if($request->user()->currentAccessToken() instanceof PersonalAccessToken, 403);
        $access = $request->validate(['cash_flow_account_link' => ['required', 'boolean']]);

        return $this->saveOverrides($request, $accountId, $access, requireShareholders: (bool) $access['cash_flow_account_link']);
    }

    private function saveOverrides(Request $request, int $accountId, array $access, bool $requireShareholders = false): JsonResponse
    {
        return DB::transaction(function () use ($request, $accountId, $access, $requireShareholders): JsonResponse {
            // Grants and successful account edits must take the company lock in the same order.
            Company::query()->lockForUpdate()->findOrFail($request->user()->company_id);
            $user = User::query()->portalAccounts()->lockForUpdate()->findOrFail($accountId);
            abort_if($requireShareholders && ! $user->portalAccess()['shareholders'], 422, 'This account needs Shareholders access before editing can be enabled.');

            $user->portal_access = array_replace(
                $user->portal_access ?? [],
                array_map(static fn ($value) => is_array($value) || $value === null ? $value : (bool) $value, $access),
            );
            $user->saveOrFail();

            return $this->payload($this->account($user))->header('Cache-Control', 'private, no-store');
        }, 3);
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
                'coop' => $user->portal_access['coop'] ?? null,
                'cash_flow_account_link' => $user->portal_access['cash_flow_account_link'] ?? null,
                'shareholder_document_upload' => $user->portal_access['shareholder_document_upload'] ?? null,
                'shareholder_document_companies' => $user->portal_access['shareholder_document_companies'] ?? null,
            ],
        ];
    }
}
