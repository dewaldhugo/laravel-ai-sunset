<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class MultiReturnAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Pick a model by environment.';
    }

    public function model(): string
    {
        if (app()->isProduction()) {
            return 'gpt-4o';
        }

        return 'gpt-4o-mini';
    }
}
