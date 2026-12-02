<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

final class DriverContact
{
    public static function isValid(?string $contact): bool
    {
        return preg_match('/^\+?(?:[ ().-]*[0-9]){7,15}[ ().-]*$/D', trim($contact ?? '')) === 1;
    }

    public static function digits(string $contact): string
    {
        $digits = preg_replace('/[^0-9]/', '', $contact);

        return preg_match('/^09[0-9]{9}$/', $digits) ? '63'.substr($digits, 1) : $digits;
    }

    /** @return list<string> */
    public static function storedVariants(string $contact): array
    {
        $digits = self::digits($contact);

        return preg_match('/^639[0-9]{9}$/', $digits)
            ? [$digits, '0'.substr($digits, 2)]
            : [$digits];
    }
}
