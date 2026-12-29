<?php

declare(strict_types=1);

namespace App\Domain\Hr\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Requests\EmployeeRequest;
use App\Domain\Hr\Requests\ModuleAssignmentRequest;
use App\Domain\Hr\Requests\RoleAssignmentRequest;
use App\Domain\Hr\Requests\StaffAccountRequest;
use App\Domain\Hr\Resources\EmployeeResource;
use App\Domain\Hr\Services\EmployeeService;
use App\Domain\Hr\Services\StaffAccountService;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Resources\MeResource;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeController extends ApiController
{
    public function __construct(
        private readonly EmployeeService $employees,
        private readonly StaffAccountService $accounts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->employees->paginate(
            [
                ...$this->filters($request),
                ...$request->only(['position', 'department', 'employment_type']),
                ...$request->has('has_account') ? ['has_account' => $request->boolean('has_account')] : [],
            ],
            $this->perPage($request, 50),
        );

        return $this->collection(EmployeeResource::collection($page), $page);
    }

    public function show(Employee $employee): JsonResponse
    {
        return $this->item(new EmployeeResource($employee));
    }

    public function store(EmployeeRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $employee = $this->employees->register($request->toData(), $request->photo(), $request->toLicence());
            $credentials = $this->accounts->provision($employee);

            return $this->item(new EmployeeResource($employee->refresh()), $credentials ? ['credentials' => $credentials] : [], 201)
                ->header('Cache-Control', 'no-store');
        });
    }

    public function update(EmployeeRequest $request, Employee $employee): JsonResponse
    {
        return $this->item(new EmployeeResource(
            $this->employees->edit($employee, $request->toData(), $request->photo(), $request->toLicence())
        ));
    }

    public function destroy(Employee $employee): JsonResponse
    {
        DB::transaction(function () use ($employee): void {
            if ($employee->user !== null) {
                $this->accounts->revokeSessions($employee->user);
            }
            $this->employees->delete($employee);
        });

        return $this->noContent();
    }

    public function overview(): JsonResponse
    {
        return $this->payload($this->employees->overview());
    }

    public function unlinkedLogins(Request $request): JsonResponse
    {
        $accounts = User::query()->portalAccounts()
            ->where('company_id', $request->user()->company_id)
            ->whereDoesntHave('employee')
            ->where(function ($users): void {
                $users->where('role', '!=', Role::Driver->value)
                    ->orWhereDoesntHave('driver.employee', fn ($employee) => $employee->whereNull('user_id'));
            })
            ->with('roleRecord')
            ->orderBy('name')->orderBy('id')
            ->paginate($this->perPage($request))
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->usesInternalDriverLogin() ? null : $user->email,
                'role_label' => $user->roleLabel(),
            ]);

        return $this->payload($accounts->items(), [
            'page' => $accounts->currentPage(),
            'per_page' => $accounts->perPage(),
            'total' => $accounts->total(),
        ]);
    }

    public function createAccount(StaffAccountRequest $request, Employee $employee): JsonResponse
    {
        $credentials = $this->accounts->createFor(
            employee: $employee,
            email: (string) $request->input('email'),
            role: $request->role(),
        );

        return $this->item(
            new EmployeeResource($employee->refresh()->load(['user', 'driver'])),
            ['credentials' => $credentials],
            status: 201,
        )->header('Cache-Control', 'no-store');
    }

    public function linkOwnAdministratorLogin(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->accounts->linkOwnAdministratorLogin($user);

        return $this->item(new MeResource($user->refresh()));
    }

    public function linkAdministrator(Request $request, Employee $employee): JsonResponse
    {
        $linked = $this->accounts->linkAdministrator($employee, $request->user());

        return $this->item(new EmployeeResource($linked->load(['user', 'driver'])));
    }

    public function assignRole(RoleAssignmentRequest $request, Employee $employee): JsonResponse
    {
        abort_if($employee->user === null, 422, 'This employee has no account to assign a role to.');

        $this->accounts->assignRole($employee->user, $request->role());

        return $this->item(new EmployeeResource($employee->refresh()->load(['user', 'driver'])));
    }

    public function enableDriverLogin(Employee $employee): JsonResponse
    {
        $credentials = $this->accounts->enableDriverLogin($employee);

        return $this->item(new EmployeeResource($employee->refresh()->load(['user', 'driver'])), ['credentials' => $credentials], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function resetPassword(Request $request, Employee $employee): JsonResponse
    {
        $credentials = $this->accounts->resetTemporaryPassword($employee, $request->user());

        return $this->item(new EmployeeResource($employee->refresh()->load(['user', 'driver'])), ['credentials' => $credentials])
            ->header('Cache-Control', 'no-store');
    }

    public function modules(Employee $employee): JsonResponse
    {
        abort_if($employee->user === null, 422, 'This employee has no account yet.');

        return $this->payload($this->accounts->moduleState($employee->user));
    }

    public function assignModules(ModuleAssignmentRequest $request, Employee $employee): JsonResponse
    {
        abort_if($employee->user === null, 422, 'This employee has no account yet.');

        $result = $this->accounts->assignModules($employee->user, $request->modules());

        return $this->payload(
            $this->accounts->moduleState($employee->user->refresh()),
            $result['rejected'] === [] ? [] : ['rejected' => $result['rejected']],
        );
    }
}
