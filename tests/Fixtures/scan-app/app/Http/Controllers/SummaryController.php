<?php

namespace App\Http\Controllers;

use App\Ai\Agents\AttributeAgent;
use App\Ai\Agents\FailoverListAgent;
use App\Ai\Agents\MethodAgent;
use App\Ai\Agents\PlainAgent;
use App\Support\NotAnAgent;
use Illuminate\Http\Request;

use function Laravel\Ai\agent;

class SummaryController
{
    public function helperCall(): mixed
    {
        return agent('Summarise this.')->prompt('text', provider: 'openai', model: 'gpt-4o');
    }

    public function newAgent(): mixed
    {
        return (new MethodAgent)->prompt('text', provider: 'openai', model: 'gpt-4o-mini');
    }

    public function positionalArguments(): mixed
    {
        return PlainAgent::make()->stream('text', [], 'anthropic', 'claude-3-haiku-20240307');
    }

    public function typedParameter(AttributeAgent $agent): mixed
    {
        return $agent->prompt('text', model: 'claude-3-haiku-20240307');
    }

    public function assignedVariable(): mixed
    {
        $summary = FailoverListAgent::make();

        return $summary->queue('text', provider: 'gemini', model: 'gemini-2.5-pro');
    }

    public function broadcasting(mixed $channel): void
    {
        PlainAgent::make()->broadcast('text', $channel, [], false, 'openai', 'gpt-4o');
        PlainAgent::make()->broadcastNow('text', $channel, [], 'openai', 'gpt-4o-mini');
    }

    public function providerOnly(): mixed
    {
        return (new MethodAgent)->prompt('text', provider: 'anthropic');
    }

    public function dynamicModel(Request $request): mixed
    {
        $model = $request->input('model');

        return agent('Whatever.')->prompt('text', provider: 'openai', model: $model);
    }

    public function spreadArguments(array $arguments): mixed
    {
        return agent('Whatever.')->prompt(...$arguments);
    }

    public function notAnAgent(): string
    {
        return (new NotAnAgent)->prompt('text', [], 'anthropic', 'claude-3-opus-20240229');
    }

    public function noModelAtAll(): mixed
    {
        return agent('Plain call.')->prompt('text');
    }
}
