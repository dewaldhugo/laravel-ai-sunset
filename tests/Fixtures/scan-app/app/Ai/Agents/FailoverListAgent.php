<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

// The SDK ignores the model when the provider is a list, so "gpt-5-ignored" must not be reported.
#[Model('gpt-5-ignored')]
class FailoverListAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Translate the text.';
    }

    public function provider(): array
    {
        return ['openai', 'anthropic'];
    }
}
