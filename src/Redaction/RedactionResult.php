<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction;

/**
 * The fields of a capture after redaction, and how many values were replaced.
 */
final readonly class RedactionResult
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(public array $fields, public int $replacements) {}
}
