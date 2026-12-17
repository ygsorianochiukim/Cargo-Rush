<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Customer\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerRateDrafts
{
    /** @return array{customers: int, added: int} */
    public function copyBandsToOtherCustomers(Customer $source): array
    {
        return DB::transaction(function () use ($source): array {
            $rates = $source->rates()->bookable()->whereNotNull('zone_rate')->whereNull('copied_from_rate_id')
                ->with('sourceBracket:id,driver_salary_cents,helper_salary_cents,allowance_cents')->get()
                ->reject(fn ($rate): bool => $rate->isTransferredBand());
            if ($rates->isEmpty()) {
                throw ValidationException::withMessages(['customer' => 'Choose a customer with published pricing bands to copy.']);
            }

            $customers = Customer::query()->whereKeyNot($source->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $added = 0;
            $updatedCustomers = 0;
            foreach ($customers as $customer) {
                $existing = $customer->rates()->whereIn('copied_from_rate_id', $rates->modelKeys())->pluck('copied_from_rate_id')->flip();
                $startingCount = $added;
                foreach ($rates as $rate) {
                    if ($existing->has($rate->id)) {
                        continue;
                    }

                    $rules = $rate->zone_rate;
                    $rules['bracket'] = array_replace($rules['bracket'], $rate->cardCrewRates());
                    $customer->rates()->make($rate->only(['label', 'amount_cents', 'notes']))->forceFill([
                        'zone_rate' => $rules,
                        'is_draft' => true,
                        'copied_from_rate_id' => $rate->id,
                    ])->saveOrFail();
                    $added++;
                }
                $updatedCustomers += (int) ($added > $startingCount);
            }

            return ['customers' => $updatedCustomers, 'added' => $added];
        }, 3);
    }
}
