<?php

namespace App\Ai\Agents;

use App\Ai\AiModel;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

#[Provider('openai')]
#[Model(AiModel::Smart->value)]
class EnumAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return 'Tag the document.';
    }
}
