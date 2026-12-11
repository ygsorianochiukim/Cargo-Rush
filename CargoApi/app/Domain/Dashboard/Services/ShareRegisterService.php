<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Dashboard\Models\SharePurchase;
use App\Domain\Tenancy\Models\Company;

class ShareRegisterService
{
    public function register(Company $company): array
    {
        $register = $company->share_register ?? ['version' => 0, 'holdings' => [], 'updated_at' => null];
        $purchases = SharePurchase::query()->where('share_purchases.company_id', $company->id)
            ->where('share_purchases.status', SharePurchase::COMPLETED)
            ->join('users', 'users.id', '=', 'share_purchases.buyer_id')
            ->groupBy('users.id', 'users.name')->orderBy('users.name')->orderBy('users.id')
            ->select('users.name')->selectRaw('SUM(shares) as shares')->get()
            ->map(fn (SharePurchase $purchase): array => ['name' => $purchase->name, 'shares' => $purchase->shares])->all();

        return [
            ...$register,
            'purchased_holdings' => $purchases,
            'total_shares' => $this->total($register['holdings']) + $this->total($purchases),
        ];
    }

    public function availability(Company $company): array
    {
        $offer = $company->share_offer;
        $issued = $this->total($company->share_register['holdings'] ?? []) +
            (int) SharePurchase::query()->where('company_id', $company->id)->where('status', SharePurchase::COMPLETED)->sum('shares');

        return [
            'authorized_shares' => $offer['authorized_shares'] ?? null,
            'unit_price_cents' => $offer['unit_price_cents'] ?? null,
            'issued_shares' => $issued,
            'available_shares' => max(0, ($offer['authorized_shares'] ?? 0) - $issued),
        ];
    }

    public function total(array $holdings): int
    {
        return (int) array_sum(array_column($holdings, 'shares'));
    }
}
