<?php

namespace App\Legacy\vendor;

use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

// A folder named "vendor" is excluded by default, so this model must not be reported.
#[Model('gpt-3.5-turbo-excluded')]
class OldAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Old.';
    }
}
