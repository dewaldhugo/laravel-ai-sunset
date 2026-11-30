<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\Luhn;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces payment card numbers: 13 to 19 digits, written with or without spaces or dashes,
 * that pass the Luhn check. A long number that fails the check (an order number, say) is left alone.
 * Some long ids pass the check by chance. They are replaced too, because redacting too much is the safe mistake.
 *
 * Placeholder: `[CARD_1]`.
 */
final class CardRedactor implements Redactor
{
    public function name(): string
    {
        return 'card';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/',
            static function (array $match) use ($context): string {
                $digits = preg_replace('/\D/', '', $match[0]) ?? '';

                // No card network issues numbers that start with 0. Such a number is more likely a phone number.
                return $digits[0] !== '0' && Luhn::isValid($digits) ? $context->placeholder('CARD', $digits) : $match[0];
            },
            $text,
        );
    }
}
