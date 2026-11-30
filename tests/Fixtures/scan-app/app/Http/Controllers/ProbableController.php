<?php

namespace App\Http\Controllers;

use Laravel\Ai\Enums\Lab;

class ProbableController
{
    public function __construct(private object $client) {}

    public function literal(): mixed
    {
        // The scan cannot prove what $this->client is, but the file uses the AI SDK and the model is a plain string.
        return $this->client->prompt('text', provider: Lab::OpenAI, model: 'gpt-4o-mini');
    }

    public function notLiteral(string $model): mixed
    {
        return $this->client->prompt('text', provider: Lab::OpenAI, model: $model);
    }
}
