<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Enums\SkipReason;

/**
 * The sampler's answer for one run.
 */
final readonly class SamplingDecision
{
    /**
     * @param  bool  $sampled  True when the run will be captured if it completes.
     * @param  SkipReason|null  $skipped  Set when the run was picked, then refused. Null for a run that was not picked.
     */
    private function __construct(public bool $sampled, public ?SkipReason $skipped = null) {}

    /**
     * The run will be captured.
     */
    public static function capture(): self
    {
        return new self(true);
    }

    /**
     * The run was not picked. This is the normal case, and it is not counted.
     */
    public static function notPicked(): self
    {
        return new self(false);
    }

    /**
     * The run was picked and then refused, for a reason that is counted.
     */
    public static function refused(SkipReason $reason): self
    {
        return new self(false, $reason);
    }
}
