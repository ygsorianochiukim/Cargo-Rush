<?php

declare(strict_types=1);

namespace App\Domain\Identity\Controllers;

use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Repositories\AccessRepository;
use App\Domain\Identity\Requests\PositionRequest;
use App\Domain\Identity\Requests\RoleRequest;
use App\Domain\Identity\Resources\PositionResource;
use App\Domain\Identity\Resources\RoleResource;
use App\Domain\Identity\Services\AccessService;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AccessController extends ApiController
{
    public function __construct(
        private readonly AccessService $access,
        private readonly AccessRepository $repository,
    ) {}

    public function roles(Request $request): JsonResponse
    {
        $roles = $this->repository->roles($request->boolean('active'));

        return $this->collection(RoleResource::collection($roles), $roles);
    }

    public function storeRole(RoleRequest $request): JsonResponse
    {
        return $this->item(
            new RoleResource($this->access->createRole($request->validated())),
            status: 201,
        );
    }

    public function updateRole(RoleRequest $request, Role $role): JsonResponse
    {
        return $this->item(new RoleResource($this->access->updateRole($role, $request->validated())));
    }

    public function destroyRole(Role $role): JsonResponse
    {
        $this->access->deleteRole($role);

        return $this->noContent();
    }

    public function permissions(): JsonResponse
    {
        return $this->payload($this->repository->permissionGroups());
    }

    public function positions(Request $request): JsonResponse
    {
        $positions = $this->repository->positions($request->boolean('active'));

        return $this->collection(PositionResource::collection($positions), $positions);
    }

    public function storePosition(PositionRequest $request): JsonResponse
    {
        return $this->item(
            new PositionResource($this->access->createPosition($request->validated())),
            status: 201,
        );
    }

    public function updatePosition(PositionRequest $request, Position $position): JsonResponse
    {
        return $this->item(
            new PositionResource($this->access->updatePosition($position, $request->validated())),
        );
    }

    public function destroyPosition(Position $position): JsonResponse
    {
        if ($this->access->deletePosition($position)) {
            return $this->noContent();
        }

        return $this->item(
            new PositionResource($position->refresh()),
            ['retired' => true, 'reason' => 'Employees hold this position, so it was switched off rather than deleted.'],
        );
    }

    public function hiringPositions(): JsonResponse
    {
        return $this->payload(Position::query()->orderBy('name')
            ->get(['id', 'name', 'job_description', 'qualifications'])
            ->map->hiringDetails()->all());
    }

    public function updateHiringDetails(Request $request, Position $position): JsonResponse
    {
        $input = $request->validate([
            'job_description' => ['present', 'nullable', 'string', 'max:350'],
            'qualifications' => ['present', 'array', 'list', 'max:5'],
            'qualifications.*' => ['required', 'string', 'max:80'],
        ]);
        $position->update([
            'job_description' => $input['job_description'],
            'qualifications' => array_map(Str::squish(...), $input['qualifications']),
        ]);

        return $this->payload($position->hiringDetails());
    }
}
