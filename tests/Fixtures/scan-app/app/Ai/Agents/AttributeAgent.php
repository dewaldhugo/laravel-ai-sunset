<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[Provider('anthropic')]
#[Model('claude-3-5-haiku-20241022')]
class AttributeAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Write a short summary.';
    }
}
