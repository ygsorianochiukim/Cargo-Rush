<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Services\DriverPayService;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DriverPayController extends ApiController
{
    public function __invoke(Request $request, DriverPayService $pay): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->systemRole() === Role::Driver, 403);

        $validated = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = isset($validated['month']) ? Carbon::parse($validated['month'].'-01') : now()->startOfMonth();

        $employees = Employee::query()->where(function ($employees) use ($user): void {
            $employees->where('user_id', $user->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('user_id')
                    ->whereHas('driver', fn ($driver) => $driver->where('user_id', $user->id)));
        })->limit(2)->get();

        abort_unless($employees->count() === 1, 404, 'Ask the office to link your employee payroll record.');

        return $this->payload($pay->forMonth($employees->first(), $month));
    }
}
