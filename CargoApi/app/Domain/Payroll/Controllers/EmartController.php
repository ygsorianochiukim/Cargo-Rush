<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\EmartProduct;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Services\EmartCheckout;
use App\Domain\Payroll\Services\StoreCreditService;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmartController extends ApiController
{
    public function overview(Request $request, StoreCreditService $ledger): JsonResponse
    {
        $employee = $this->employee($request);
        $receipts = StoreCredit::query()->forEmployee($employee->getKey())
            ->whereNotNull('emart_checkout_key')->inLedgerOrder()->paginate($this->perPage($request));

        return $this->payload([
            'checkout_enabled' => EmartCheckout::enabled($employee->company_id),
            'authorization_text' => EmartCheckout::authorization($employee),
            'mart_loan_term' => PayrollDeductionSettings::for($employee->company)['mart_loan_term'],
            'crew_loan_term' => $employee->driver_id ? PayrollDeductionSettings::for($employee->company)['crew_loan_term'] : null,
            'balance_cents' => $ledger->balanceFor($employee->getKey()),
            'receipts' => $receipts->through($this->receipt(...))->items(),
        ], ['page' => $receipts->currentPage(), 'last_page' => $receipts->lastPage()]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->employee($request);
        $input = $request->validate(['barcode' => ['required', 'string', 'max:64']]);
        $product = EmartProduct::query()->where('barcode', EmartProduct::barcode($input['barcode']))
            ->where('active', true)->first();
        abort_if($product === null, 404, 'This barcode is not in the eMart catalog.');

        return $this->payload($product->toArray());
    }

    public function availableProducts(Request $request): JsonResponse
    {
        $this->employee($request);
        $search = $request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? '';
        $products = EmartProduct::query()->where('active', true)->where('stock', '>', 0)
            ->when($search !== '', fn ($query) => $query->whereLike('name', '%'.$search.'%'))
            ->orderBy('name')->orderBy('id')->paginate($this->perPage($request));

        return $this->payload($products->items(), [
            'page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
        ]);
    }

    public function checkout(Request $request, EmartCheckout $checkout): JsonResponse
    {
        $employee = $this->employee($request);
        $data = $request->validate([
            'checkout_key' => ['required', 'uuid'],
            'authorization_text' => ['required', 'string', 'max:500'],
            'authorized' => ['accepted'],
            'items' => ['required', 'array', 'list', 'max:20'],
            'items.*.product_id' => ['required', 'ulid', 'distinct:ignore_case'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'items.*.price_cents' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $entry = $checkout->charge($employee, $request->user(), $data);

        return $this->payload($this->receipt($entry))->setStatusCode($entry->wasRecentlyCreated ? 201 : 200);
    }

    public function products(Request $request, Tenant $tenant): JsonResponse
    {
        $products = EmartProduct::query()->orderBy('name')->orderBy('id')->paginate($this->perPage($request));

        return $this->payload($products->items(), [
            'page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'checkout_enabled' => EmartCheckout::enabled($tenant->id()),
        ]);
    }

    public function createProduct(Request $request, Tenant $tenant): JsonResponse
    {
        $input = $this->productInput($request, $tenant);
        try {
            $product = EmartProduct::create(['barcode' => null, ...$input]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['barcode' => 'This barcode is already in the catalog.']);
        }

        return $this->payload($product->toArray())->setStatusCode(201);
    }

    public function updateProduct(Request $request, Tenant $tenant, EmartProduct $product): JsonResponse
    {
        $input = $this->productInput($request, $tenant, $product);
        $expectedStock = (int) $request->validate(['expected_stock' => ['required', 'integer', 'min:0']])['expected_stock'];

        return DB::transaction(function () use ($product, $input, $expectedStock): JsonResponse {
            $locked = EmartProduct::query()->lockForUpdate()->findOrFail($product->getKey());
            abort_if($locked->stock !== $expectedStock, 409, 'Stock changed while you were editing. Reload the product and try again.');
            try {
                $locked->update($input);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['barcode' => 'This barcode is already in the catalog.']);
            }

            return $this->payload($locked->toArray());
        });
    }

    private function employee(Request $request): Employee
    {
        $employee = EmartCheckout::employeeFor($request->user());
        abort_if($employee === null, 403, 'eMart is available to active employees with a linked account.');

        return $employee;
    }

    private function productInput(Request $request, Tenant $tenant, ?EmartProduct $product = null): array
    {
        if (is_string($request->input('barcode'))) {
            $barcode = EmartProduct::barcode($request->input('barcode'));
            $request->merge(['barcode' => $barcode === '' ? null : $barcode]);
        }
        $unique = Rule::unique('emart_products', 'barcode')->where('company_id', $tenant->id());

        return $request->validate([
            'barcode' => ['nullable', 'string', 'max:64', $product ? $unique->ignore($product) : $unique],
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(EmartProduct::CATEGORIES)],
            'price_cents' => ['required', 'integer', 'min:1', 'max:1000000'],
            'stock' => ['required', 'integer', 'between:0,1000000'],
            'active' => ['required', 'boolean'],
        ]);
    }

    private function receipt(StoreCredit $entry): array
    {
        return [
            'id' => $entry->getKey(),
            'charged_on' => $entry->charged_on->toDateString(),
            'amount_cents' => $entry->amount_cents,
            'items' => $entry->emart_receipt['items'],
        ];
    }
}
