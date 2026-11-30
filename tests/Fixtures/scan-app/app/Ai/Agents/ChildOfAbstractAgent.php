<?php

namespace App\Ai\Agents;

use Stringable;

class ChildOfAbstractAgent extends AbstractBaseAgent
{
    public function instructions(): Stringable|string
    {
        return 'Child of an abstract agent.';
    }
}
