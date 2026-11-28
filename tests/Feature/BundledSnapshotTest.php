<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\LiteLlmMapper;
use DewaldHugo\Sunset\Contracts\CatalogSource;

beforeEach(function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);
});

it('ships a valid snapshot with many text models', function (): void {
    $path = dirname(__DIR__, 2).'/resources/catalog/litellm-snapshot.json';
    $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    expect($decoded['_meta']['models'])->toBe(count($decoded['models']))
        ->and(count($decoded['models']))->toBeGreaterThan(1000)
        ->and($decoded['_meta']['generated_at'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
});

it('keeps only the fields Sunset uses', function (): void {
    $path = dirname(__DIR__, 2).'/resources/catalog/litellm-snapshot.json';
    $models = (new LiteLlmMapper)->decodeSnapshot((string) file_get_contents($path));

    $fields = [];
    foreach ($models as $entry) {
        foreach (array_keys($entry) as $field) {
            $fields[$field] = true;
        }
    }

    expect(array_keys($fields))->toEqualCanonicalizing([
        'litellm_provider', 'mode', 'input_cost_per_token', 'output_cost_per_token', 'cache_read_input_token_cost', 'deprecation_date',
    ]);
});

it('resolves well-known models from the snapshot without any network', function (string $provider, string $model): void {
    $resolution = app(CatalogSource::class)->resolve($provider, $model);

    expect($resolution->isFound())->toBeTrue()
        ->and($resolution->record?->inputPerMillion)->toBeFloat()
        ->and($resolution->record?->source)->toBe('litellm');
})->with([
    ['anthropic', 'claude-haiku-4-5-20251001'],
    ['openai', 'gpt-4o'],
    ['gemini', 'gemini/gemini-2.5-pro'],
    ['gemini', 'gemini-2.5-pro'],
    ['bedrock', 'anthropic.claude-3-5-sonnet-20241022-v2:0'],
]);
