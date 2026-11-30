<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use DewaldHugo\Sunset\Contracts\ResolvesCaptureSubject;

/**
 * A subject resolver for tests: it answers with a fixed id, or fails.
 */
final class FixedSubjectResolver implements ResolvesCaptureSubject
{
    public static string|int|null $id = 'tenant-7';

    public static bool $fail = false;

    public function resolve(): string|int|null
    {
        if (self::$fail) {
            throw new \RuntimeException('No subject today.');
        }

        return self::$id;
    }
}
