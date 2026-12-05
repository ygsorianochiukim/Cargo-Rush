<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Str;

final class MarketingContact
{
    /** @return array{email: string, mobile: string, address: string, website: string, caption: string}|null */
    public static function forCompany(?Company $company): ?array
    {
        if ($company === null || ! str_starts_with(str_replace('-', '', Str::slug($company->name)), 'cargorush')) {
            return null;
        }

        $email = 'cargorush.ssrvices@gmail.com';
        $mobile = '09175407488';
        $address = 'zone 1c, regency road, iponan, cagayan de oro city';
        $website = 'https://www.cargorush-logistics.com/';

        return [
            'email' => $email,
            'mobile' => $mobile,
            'address' => $address,
            'website' => $website,
            'caption' => "Visit our website: {$website}\nEmail: {$email}\nMobile: {$mobile}\nAddress: {$address}",
        ];
    }
}
