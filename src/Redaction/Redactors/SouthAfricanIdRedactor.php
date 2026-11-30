<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\Luhn;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces South African ID numbers.
 *
 * An ID has 13 digits: YYMMDD (date of birth), SSSS (sequence), C (0 for a citizen, 1 for a
 * resident), A (a legacy digit), Z (a Luhn check digit). A 13-digit number is replaced only
 * when its date is a real date, its citizenship digit is 0 or 1, and the Luhn check passes.
 *
 * It runs before the card redactor, because a 13-digit ID can also pass the card check.
 *
 * Placeholder: `[SA_ID_1]`.
 */
final class SouthAfricanIdRedactor implements Redactor
{
    public function name(): string
    {
        return 'south-african-id';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/(?<!\d)\d{13}(?!\d)/',
            fn (array $match): string => $this->isValid($match[0]) ? $context->placeholder('SA_ID', $match[0]) : $match[0],
            $text,
        );
    }

    private function isValid(string $digits): bool
    {
        $year = (int) substr($digits, 0, 2);
        $month = (int) substr($digits, 2, 2);
        $day = (int) substr($digits, 4, 2);

        // The century is not part of the number, so a date is valid if it exists in either one.
        if (! checkdate($month, $day, 1900 + $year) && ! checkdate($month, $day, 2000 + $year)) {
            return false;
        }

        return in_array($digits[10], ['0', '1'], true) && Luhn::isValid($digits);
    }
}
