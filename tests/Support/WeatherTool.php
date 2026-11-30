<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A tool for capture tests. It must never be run: capture only reads its definition.
 */
class WeatherTool implements Tool
{
    public function description(): Stringable|string
    {
        return 'Get the weather for a city. Example contact: weather@example.com';
    }

    public function handle(Request $request): Stringable|string
    {
        throw new \LogicException('Capture must never run a tool.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'city' => $schema->string()->description('The city name')->required(),
            'units' => $schema->string()->enum(['metric', 'imperial']),
        ];
    }
}
