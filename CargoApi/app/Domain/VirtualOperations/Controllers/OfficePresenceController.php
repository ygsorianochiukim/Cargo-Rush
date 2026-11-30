<?php

declare(strict_types=1);

namespace App\Domain\VirtualOperations\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\VirtualOperations\Services\OfficePresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfficePresenceController extends ApiController
{
    public function __invoke(Request $request, OfficePresence $presence): JsonResponse
    {
        $input = $request->validate([
            'tab' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
            'page' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9 &\-]+$/D'],
            'task' => ['nullable', Rule::in(['Adding a trip', 'Editing a trip'])],
            'tab_status' => ['required', Rule::in(['active', 'background'])],
        ]);

        $user = $request->user();
        $session = $presence->sessionKey($request);
        if ($session !== null && $user->company_id !== null
            && Employee::query()->onStaff()->where('user_id', $user->id)->exists()) {
            $presence->report($user, $session, $input['tab'], [
                'page' => $input['page'],
                'task' => $input['task'] ?? null,
                'tab_status' => $input['tab_status'],
            ]);
        }

        return $this->noContent();
    }
}
