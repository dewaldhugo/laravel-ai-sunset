<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * A second agent class, used to check that usage is counted per agent.
 */
class OtherAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'You are another test agent.';
    }
}
