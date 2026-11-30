<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class ConstAgent implements Agent
{
    use Promptable;

    private const MODEL = 'claude-sonnet-5-'.'5';

    public function instructions(): Stringable|string
    {
        return 'Check the grammar.';
    }

    public function model(): string
    {
        return self::MODEL;
    }
}
