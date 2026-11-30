<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[UseCheapestModel]
class CheapestAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Classify the ticket.';
    }
}
