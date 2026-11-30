<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class PlainAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Say hello.';
    }
}
