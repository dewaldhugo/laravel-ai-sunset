<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction;

/**
 * The Luhn check digit test used by payment cards and South African ID numbers.
 */
final class Luhn
{
    /**
     * Whether a string of digits passes the Luhn check.
     */
    public static function isValid(string $digits): bool
    {
        if ($digits === '' || ! ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        $double = false;

        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $digit = (int) $digits[$index];

            if ($double) {
                $digit *= 2;

                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
