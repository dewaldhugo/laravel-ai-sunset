<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class DynamicAgent implements Agent
{
    use Promptable;

    public function __construct(private string $chosenModel) {}

    public function instructions(): Stringable|string
    {
        return 'Do whatever the tenant configured.';
    }

    public function model(): string
    {
        return $this->chosenModel;
    }
}
