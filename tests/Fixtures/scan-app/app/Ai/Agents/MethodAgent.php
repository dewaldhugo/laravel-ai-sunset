<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Stringable;

class MethodAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Answer support questions.';
    }

    public function provider(): Lab
    {
        return Lab::OpenAI;
    }

    public function model(): string
    {
        return 'gpt-4o';
    }
}
