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
        $role = $user->systemRole();
        abort_if(in_array($role, [Role::Customer, Role::Trucker, Role::TruckerDriver], true), 403);

        $validated = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = isset($validated['month']) ? Carbon::parse($validated['month'].'-01') : now()->startOfMonth();

        $employees = Employee::query()->where(function ($employees) use ($user, $role): void {
            $employees->where('user_id', $user->id);
            if ($role === Role::Driver) {
                $employees->orWhere(fn ($legacy) => $legacy->whereNull('user_id')
                    ->whereHas('driver', fn ($driver) => $driver->where('user_id', $user->id)));
            }
        })->limit(2)->get();

        abort_if($role !== Role::Driver && $employees->isEmpty(), 403, 'Ask the office to link your employee payroll record.');
        abort_unless($employees->count() === 1, 404, 'Ask the office to link your employee payroll record.');

        return $this->payload($pay->forMonth($employees->first(), $month, $user->hasFleetTrips()));
    }
}
