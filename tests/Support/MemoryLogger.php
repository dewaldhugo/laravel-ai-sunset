<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * A logger that keeps its messages, so tests can check what was logged.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    /**
     * @param  mixed  $level
     * @param  array<array-key, mixed>  $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }

    /**
     * The logged messages at the given level.
     *
     * @return list<string>
     */
    public function messages(string $level = 'warning'): array
    {
        return array_values(array_map(
            static fn (array $record): string => $record['message'],
            array_filter($this->records, static fn (array $record): bool => $record['level'] === $level),
        ));
    }
}
