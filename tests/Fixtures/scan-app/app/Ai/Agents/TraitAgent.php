<?php

namespace App\Ai\Agents;

use App\Ai\Concerns\ChoosesModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class TraitAgent implements Agent
{
    use ChoosesModel;
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Draft a reply.';
    }
}
