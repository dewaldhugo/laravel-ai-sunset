<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\UseSmartestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[Provider('openai')]
#[UseSmartestModel]
class SmartestAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Review the contract.';
    }
}
