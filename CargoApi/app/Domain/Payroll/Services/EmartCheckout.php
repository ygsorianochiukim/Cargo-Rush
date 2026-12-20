<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\EmartProduct;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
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

    public static function authorization(Employee $employee): string
    {
        $settings = PayrollDeductionSettings::for($employee->company);
        if ($employee->driver_id && $settings['crew_loan_term']) {
            return "I authorize deductions for this eMart purchase. Crew payroll protects half of take-home pay before debt. With earnings, unpaid eligible principal and Mart balances are combined at 3% flat interest per cutoff for up to {$settings['crew_loan_term']} cutoffs, starting next cutoff.";
        }
        $term = $settings['mart_loan_term'];
        if ($term === null) {
            return self::AUTHORIZATION;
        }

        $rate = PayrollDeductionSettings::rateForTerm($settings, $term) / 100;

        return "I authorize payroll deductions for this eMart purchase. If loans, cash advances, and my Mart balance exceed 50% of take-home pay before those deductions, my full Mart balance transfers to a loan. The current policy uses up to {$term} payroll cutoff(s) at {$rate}% interest on the remaining principal per cutoff, starting next cutoff.";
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
            $authorization = self::authorization($employee);
            abort_unless($input['authorization_text'] === $authorization, 422, 'Review the current payroll authorization before checking out.');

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
                    'authorization' => $authorization,
                    'authorized_at' => now()->toISOString(),
                    'authorized_by' => $user->name,
                ],
            ], $user->getKey());
        }, 3);
    }
}
