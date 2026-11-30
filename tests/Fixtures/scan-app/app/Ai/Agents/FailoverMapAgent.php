<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[Provider(['openai' => 'gpt-4o', 'anthropic' => 'claude-3-5-haiku-20241022'])]
class FailoverMapAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Extract the invoice fields.';
    }
}
