<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use DewaldHugo\Sunset\Attributes\WithoutCapture;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * An agent that is kept out of capture.
 */
#[WithoutCapture]
class OptedOutAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Payroll answers. Never capture me.';
    }
}
