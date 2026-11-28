<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\LiteLlmMapper;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Exceptions\CatalogException;

function miniRaw(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/catalog/litellm-mini.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('keeps only text models and only the fields Sunset uses', function (): void {
    $trimmed = (new LiteLlmMapper)->trim(miniRaw());

    expect(array_keys($trimmed))->toBe([
        'azure/gpt-4o',
        'claude-haiku-4-5-20251001',
        'claude-old-20240101',
        'gemini/gemini-2.5-pro',
        'gpt-4o',
        'gpt-4o-2024-08-06',
    ])->and(array_keys($trimmed['claude-haiku-4-5-20251001']))->toEqualCanonicalizing([
        'litellm_provider', 'mode', 'input_cost_per_token', 'output_cost_per_token', 'cache_read_input_token_cost',
    ]);
});

it('skips the sample spec, bad entries and entries without a provider', function (): void {
    $trimmed = (new LiteLlmMapper)->trim(miniRaw());

    expect($trimmed)->not->toHaveKeys(['sample_spec', 'broken-entry', 'no-provider', 'text-embedding-3-small', 'dall-e-3']);
});

it('converts prices to dollars per million tokens', function (): void {
    $mapper = new LiteLlmMapper;
    $records = collect($mapper->records($mapper->trim(miniRaw())))->keyBy('modelId');

    $haiku = $records['claude-haiku-4-5-20251001'];

    expect($haiku->inputPerMillion)->toBe(1.0)
        ->and($haiku->outputPerMillion)->toBe(5.0)
        ->and($haiku->cachedInputPerMillion)->toBe(0.1)
        ->and($haiku->source)->toBe('litellm')
        ->and($haiku->sourceUrl)->toBe(LiteLlmMapper::SOURCE_URL);
});

it('does not turn float noise into the price', function (): void {
    $mapper = new LiteLlmMapper;
    $records = $mapper->records(['m' => ['litellm_provider' => 'openai', 'mode' => 'chat', 'input_cost_per_token' => 1.1e-7]]);

    expect($records[0]->inputPerMillion)->toBe(0.11);
});

it('leaves a missing price as null', function (): void {
    $mapper = new LiteLlmMapper;
    $records = collect($mapper->records($mapper->trim(miniRaw())))->keyBy('modelId');

    expect($records['claude-haiku-4-5-20251001']->cachedInputPerMillion)->not->toBeNull()
        ->and($records['claude-old-20240101']->cachedInputPerMillion)->toBeNull();
});

it('removes the provider prefix from the model id and maps the provider', function (): void {
    $mapper = new LiteLlmMapper;
    $records = $mapper->records($mapper->trim(miniRaw()));

    $pairs = array_map(static fn ($r): string => $r->provider.':'.$r->modelId, $records);

    expect($pairs)->toContain('gemini:gemini-2.5-pro', 'azure:gpt-4o', 'anthropic:claude-haiku-4-5-20251001');
});

it('reads a retirement date', function (): void {
    $mapper = new LiteLlmMapper;
    $records = collect($mapper->records($mapper->trim(miniRaw())))->keyBy(fn ($r): string => $r->provider.':'.$r->modelId);

    expect($records['openai:gpt-4o']->deprecationDate?->format('Y-m-d'))->toBe('2027-01-14');
});

it('treats an unreadable date as no date', function (): void {
    $mapper = new LiteLlmMapper;
    $records = collect($mapper->records($mapper->trim(miniRaw())))->keyBy(fn ($r): string => $r->provider.':'.$r->modelId);

    expect($records['gemini:gemini-2.5-pro']->deprecationDate)->toBeNull();
});

it('builds an index that resolves real-looking ids', function (): void {
    $mapper = new LiteLlmMapper;
    $index = $mapper->index($mapper->trim(miniRaw()));

    expect($index->resolve('anthropic', 'claude-haiku-4-5')->record?->modelId)->toBe('claude-haiku-4-5-20251001')
        ->and($index->resolve('openai', 'gpt-4o')->record?->deprecationDate?->format('Y-m-d'))->toBe('2027-01-14')
        ->and($index->resolve('azure', 'gpt-4o')->record?->provider)->toBe('azure')
        ->and($index->resolve('openai', 'gpt-9')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('round trips a snapshot', function (): void {
    $mapper = new LiteLlmMapper;
    $trimmed = $mapper->trim(miniRaw());

    $body = $mapper->encodeSnapshot($trimmed, ['generated_at' => '2026-11-28']);

    expect($mapper->decodeSnapshot($body))->toEqual($trimmed)
        ->and(json_decode($body, true)['_meta'])->toBe(['generated_at' => '2026-11-28']);
});

it('writes one model per line', function (): void {
    $mapper = new LiteLlmMapper;
    $body = $mapper->encodeSnapshot($mapper->trim(miniRaw()), []);

    expect(substr_count($body, "\n"))->toBe(6 + 5);
});

it('rejects a snapshot that is not valid', function (string $body): void {
    (new LiteLlmMapper)->decodeSnapshot($body);
})->with(['not json', '[]', '{"models": "x"}', '{"other": {}}'])->throws(CatalogException::class);
