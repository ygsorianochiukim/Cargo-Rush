<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\EmartProduct;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Shared\Enums\Role;
use Illuminate\Support\Facades\DB;

class EmartCheckout
{
    public const AUTHORIZATION = 'I voluntarily authorize payroll to deduct this eMart purchase. Each cutoff may deduct up to half my pay after other deductions. Any unpaid amount carries forward.';

    public function __construct(private readonly StoreCreditService $store) {}

    public static function employeeFor(User $user): ?Employee
    {
        if (in_array($user->role, [Role::Customer->value, Role::Trucker->value, Role::TruckerDriver->value], true)) {
            return null;
        }

        return $user->employee()->where('employees.company_id', $user->company_id)->onStaff()->first();
    }

    public static function enabled(?string $companyId): bool
    {
        return $companyId !== null && in_array($companyId, config('emart.payroll_company_ids', []), true);
    }

    public function charge(Employee $employee, User $user, array $input): StoreCredit
    {
        return DB::transaction(function () use ($employee, $user, $input): StoreCredit {
            Employee::query()->onStaff()->where('user_id', $user->getKey())
                ->lockForUpdate()->findOrFail($employee->getKey());
            $previous = StoreCredit::query()->forEmployee($employee->getKey())
                ->where('emart_checkout_key', $input['checkout_key'])->first();
            if ($previous !== null) {
                return $previous;
            }

            abort_unless(self::enabled($employee->company_id), 403, 'eMart payroll checkout is not enabled for this company.');
            abort_unless($input['authorization_text'] === self::AUTHORIZATION, 422, 'Review the current payroll authorization before checking out.');

            $items = collect($input['items'])->keyBy('product_id');
            $products = EmartProduct::query()->whereKey($items->keys()->all())
                ->where('active', true)->orderBy('id')->lockForUpdate()->get();
            abort_if($items->count() !== $products->count(), 409, 'A product in your cart is no longer available.');

            $total = 0;
            $lines = [];
            foreach ($products as $product) {
                $item = $items->get($product->getKey());
                abort_if($item['price_cents'] != $product->price_cents, 409, "The price of {$product->name} changed. Select it again to review the new price.");
                abort_if($product->stock < $item['quantity'], 409, "There is not enough stock for {$product->name}.");

                $quantity = (int) $item['quantity'];
                $total += $quantity * $product->price_cents;
                $product->decrement('stock', $quantity);
                $lines[] = [
                    'name' => $product->name,
                    'barcode' => $product->barcode,
                    'price_cents' => $product->price_cents,
                    'quantity' => $quantity,
                ];
            }

            return $this->store->record($employee, [
                'amount_cents' => $total,
                'description' => 'Mobile eMart purchase',
                'outlet' => 'eMart',
                'charged_on' => now('Asia/Manila')->toDateString(),
                'emart_checkout_key' => $input['checkout_key'],
                'emart_receipt' => [
                    'items' => $lines,
                    'authorization' => self::AUTHORIZATION,
                    'authorized_at' => now()->toISOString(),
                    'authorized_by' => $user->name,
                ],
            ], $user->getKey());
        }, 3);
    }
}
