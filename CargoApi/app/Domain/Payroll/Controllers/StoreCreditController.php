<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Requests\StoreCreditRequest;
use App\Domain\Payroll\Resources\StoreCreditResource;
use App\Domain\Payroll\Services\StoreCreditService;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreCreditController extends ApiController
{
    public function __construct(private readonly StoreCreditService $store) {}

    public function employees(Request $request): JsonResponse
    {
        $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $employees = Employee::query()->orderBy('last_name')->orderBy('first_name')->orderBy('id');
        $terms = preg_split('/\s+/u', trim($request->string('search')->toString()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($terms as $term) {
            $employees->whereAny(['first_name', 'last_name', 'employee_no'], 'like', '%'.$term.'%');
        }

        $page = $employees->paginate($this->perPage($request), ['id', 'employee_no', 'first_name', 'last_name']);
        $balances = $this->store->balances($page->pluck('id')->all());

        return $this->payload($page->map(fn (Employee $employee): array => [
            'id' => $employee->id,
            'employee_no' => $employee->employee_no,
            'full_name' => trim($employee->first_name.' '.$employee->last_name),
            'balance_cents' => $balances[$employee->id],
        ])->all(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function index(Employee $employee): JsonResponse
    {
        $rows = $this->store->ledgerFor($employee->getKey());

        return $this->collection(
            StoreCreditResource::collection($rows),
            $rows,
            meta: [
                'balance_cents' => $this->store->balanceFor($employee->getKey()),
            ],
        );
    }

    public function store(StoreCreditRequest $request, Employee $employee): JsonResponse
    {
        return $this->item(
            new StoreCreditResource(
                $this->store->record($employee, $request->validated(), $request->user()?->id),
            ),
            status: 201,
        );
    }

    public function destroy(StoreCredit $storeCredit): JsonResponse
    {
        $this->store->forget($storeCredit);

        return $this->noContent();
    }
}
