<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * A redactor that always fails, to check that a broken redactor stops the capture and never reaches the app.
 */
final class ThrowingRedactor implements Redactor
{
    public function name(): string
    {
        return 'throwing';
    }

    public function redact(string $text, RedactionContext $context): string
    {
        throw new \RuntimeException('The redactor is broken.');
    }
}
