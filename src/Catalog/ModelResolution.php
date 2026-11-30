<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use DewaldHugo\Sunset\Enums\MatchKind;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;

/**
 * The answer to a catalog lookup: found, not found, or ambiguous.
 *
 * Callers must treat both `NotFound` and `Ambiguous` as "unknown".
 */
final readonly class ModelResolution
{
    /**
     * @param  list<string>  $candidates  For an ambiguous result: the ids that matched.
     */
    private function __construct(
        public ResolutionOutcome $outcome,
        public ?ModelRecord $record = null,
        public ?MatchKind $match = null,
        public array $candidates = [],
    ) {}

    /**
     * A single record matched.
     */
    public static function found(ModelRecord $record, MatchKind $match): self
    {
        return new self(ResolutionOutcome::Found, $record, $match);
    }

    /**
     * Nothing matched.
     */
    public static function notFound(): self
    {
        return new self(ResolutionOutcome::NotFound);
    }

    /**
     * More than one different record matched.
     *
     * @param  list<string>  $candidates
     */
    public static function ambiguous(array $candidates): self
    {
        return new self(ResolutionOutcome::Ambiguous, candidates: $candidates);
    }

    /**
     * True when exactly one record was found.
     */
    public function isFound(): bool
    {
        return $this->outcome === ResolutionOutcome::Found;
    }
}
