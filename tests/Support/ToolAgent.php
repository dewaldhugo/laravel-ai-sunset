<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * An agent with one tool.
 */
class ToolAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'You answer weather questions.';
    }

    public function tools(): iterable
    {
        return [new WeatherTool];
    }
}
