<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * A real agent class, used to check that the agent name is recorded.
 */
class TrackedAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'You are a test agent.';
    }
}
