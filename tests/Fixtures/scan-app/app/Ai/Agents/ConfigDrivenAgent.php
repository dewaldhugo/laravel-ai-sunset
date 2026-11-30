<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[Provider('openai')]
class ConfigDrivenAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Summarise the meeting.';
    }

    public function model(): string
    {
        return config('ai-models.summary', 'gpt-4o-mini');
    }
}
