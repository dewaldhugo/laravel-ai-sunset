<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

/**
 * The result of reading a value from source code without running it.
 *
 * Either the value was found (`$reason` is null), or it could not be read and
 * `$reason` says why in plain English, for example "a variable ($model)".
 */
final readonly class Evaluation
{
    private function __construct(
        public mixed $value,
        public ?string $reason,
        public int $line,
        public ?string $file = null,
    ) {}

    /**
     * A value that was read.
     */
    public static function value(mixed $value, int $line): self
    {
        return new self($value, null, $line);
    }

    /**
     * A value that cannot be read statically.
     */
    public static function unreadable(string $reason, int $line): self
    {
        return new self(null, $reason, $line);
    }

    /**
     * The same result, tagged with the file the code was read from.
     * This matters when a method is inherited from a parent class or trait in another file.
     */
    public function inFile(string $file): self
    {
        return new self($this->value, $this->reason, $this->line, $file);
    }

    /**
     * True when the value was read.
     */
    public function isReadable(): bool
    {
        return $this->reason === null;
    }
}
