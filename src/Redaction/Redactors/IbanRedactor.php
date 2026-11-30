<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces IBANs. A value is replaced only when it passes the mod-97 check and has a
 * plausible length (15 to 34 characters), so ordinary text that looks a little like an IBAN is left alone.
 *
 * Placeholder: `[IBAN_1]`.
 */
final class IbanRedactor implements Redactor
{
    public function name(): string
    {
        return 'iban';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/\b[A-Za-z]{2}\d{2}(?: ?[A-Za-z0-9]{1,4}){2,9}\b/',
            function (array $match) use ($context): string {
                $iban = $this->longestValidStart($match[0]);

                if ($iban === null) {
                    return $match[0];
                }

                return $context->placeholder('IBAN', strtoupper(str_replace(' ', '', $iban))).substr($match[0], strlen($iban));
            },
            $text,
        );
    }

    /**
     * The longest start of the candidate that is a valid IBAN. A candidate that runs into the
     * next words ("... 32 is") is cut back one group at a time.
     */
    private function longestValidStart(string $candidate): ?string
    {
        $groups = explode(' ', $candidate);

        while ($groups !== []) {
            $attempt = implode(' ', $groups);

            if ($this->isValid($attempt)) {
                return $attempt;
            }

            array_pop($groups);
        }

        return null;
    }

    private function isValid(string $value): bool
    {
        $iban = strtoupper(str_replace(' ', '', $value));

        if (strlen($iban) < 15 || strlen($iban) > 34 || preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $iban) !== 1) {
            return false;
        }

        $rearranged = substr($iban, 4).substr($iban, 0, 4);
        $remainder = 0;

        foreach (str_split($rearranged) as $character) {
            $number = ctype_alpha($character) ? (string) (ord($character) - 55) : $character;

            foreach (str_split($number) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }
}
