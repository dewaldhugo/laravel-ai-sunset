<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces phone numbers. A phone number cannot be validated the way a card can, so this redactor
 * uses careful rules instead. A run of 9 to 15 digits is replaced when it:
 *
 * - starts with `+` or `00` (an international number), or
 * - is written in groups of two or more digits, split by spaces, dashes or brackets
 *   (`082 123 4567`, `(555) 123-4567`), or
 * - is exactly ten digits starting with `0` (a South African number without spaces).
 *
 * Dates, IP addresses, and plain long numbers such as ids are left alone. The rules will
 * miss some real numbers and replace a few things that are not phone numbers.
 *
 * Placeholder: `[PHONE_1]`.
 */
final class PhoneRedactor implements Redactor
{
    public function name(): string
    {
        return 'phone';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/(?<![\w@.\-\/])(?:\+|00)?\(?\d[\d ().\-]{7,22}\d(?![\w@])/',
            function (array $match) use ($context): string {
                $identity = $this->identityOf($match[0]);

                return $identity === null ? $match[0] : $context->placeholder('PHONE', $identity);
            },
            $text,
        );
    }

    /**
     * The normal form of the number, or null when the text is not a phone number.
     */
    private function identityOf(string $candidate): ?string
    {
        $digits = preg_replace('/\D/', '', $candidate) ?? '';
        $length = strlen($digits);

        if ($length < 9 || $length > 15) {
            return null;
        }

        if (preg_match('/^\d{4}[\-.\/]\d{1,2}[\-.\/]\d{1,2}/', $candidate) === 1
            || preg_match('/^\d{1,2}[\-.\/]\d{1,2}[\-.\/]\d{2,4}$/', $candidate) === 1
            || preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $candidate) === 1) {
            return null;
        }

        $international = str_starts_with($candidate, '+') || str_starts_with($candidate, '00');

        if ($international) {
            return '+'.(str_starts_with($candidate, '00') ? substr($digits, 2) : $digits);
        }

        if (preg_match('/^0\d{9}$/', $candidate) === 1) {
            return $digits;
        }

        $groups = preg_split('/\D+/', $candidate, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $separated = preg_match('/[ \-(]/', $candidate) === 1;

        if ($separated && count($groups) >= 2 && min(array_map('strlen', $groups)) >= 2) {
            return $digits;
        }

        return null;
    }
}
