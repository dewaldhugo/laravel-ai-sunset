<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

// Abstract classes are never prompted, and children do not inherit this attribute.
#[Model('claude-opus-5-5')]
abstract class AbstractBaseAgent implements Agent
{
    use Promptable;
}
