<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction\Redactors;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Replaces email addresses. `Jane@Example.com` and `jane@example.com` are one address and get one placeholder.
 *
 * Placeholder: `[EMAIL_1]`.
 */
final class EmailRedactor implements Redactor
{
    public function name(): string
    {
        return 'email';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        return (string) preg_replace_callback(
            '/[A-Z0-9._%+\-]+@[A-Z0-9](?:[A-Z0-9\-]*[A-Z0-9])?(?:\.[A-Z0-9](?:[A-Z0-9\-]*[A-Z0-9])?)*\.[A-Z]{2,}/i',
            static fn (array $match): string => $context->placeholder('EMAIL', strtolower($match[0])),
            $text,
        );
    }
}
