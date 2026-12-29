<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

final class DriverContact
{
    public const CREW_COMPANY = 'cargorush-trucking-services';

    public static function isEmployeeNumber(?string $identifier): bool
    {
        return preg_match('/^EMP-[0-9]{4,26}$/iD', trim($identifier ?? '')) === 1;
    }

    public static function isValid(?string $contact): bool
    {
        return preg_match('/^\+?(?:[ ().-]*[0-9]){7,15}[ ().-]*$/D', trim($contact ?? '')) === 1;
    }

    public static function digits(string $contact): string
    {
        $digits = preg_replace('/[^0-9]/', '', $contact);

        // Roster imports can lose the leading zero. Use one identity for login,
        // duplicate checks, crew linking and the sign-in rate limiter.
        return preg_match('/^0?(9[0-9]{9})$/D', $digits, $mobile) ? '63'.$mobile[1] : $digits;
    }

    /** @return list<string> */
    public static function storedVariants(string $contact): array
    {
        $digits = self::digits($contact);

        return preg_match('/^639[0-9]{9}$/', $digits)
            ? [$digits, '0'.substr($digits, 2), substr($digits, 2)]
            : [$digits];
    }
}
