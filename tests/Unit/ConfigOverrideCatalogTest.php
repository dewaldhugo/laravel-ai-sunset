<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\ConfigOverrideCatalog;
use DewaldHugo\Sunset\Catalog\ModelIdNormalizer;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Exceptions\CatalogException;

function overrides(array $items): ConfigOverrideCatalog
{
    return new ConfigOverrideCatalog(new ModelIdNormalizer, $items);
}

it('reads a full override', function (): void {
    $catalog = overrides([[
        'provider' => 'OpenAI',
        'model' => 'my-fine-tune',
        'aliases' => ['ft'],
        'retires_on' => '2027-03-01',
        'replacement' => 'openai:gpt-5',
        'input_per_million' => 2,
        'output_per_million' => 8.5,
        'cached_input_per_million' => 0.5,
        'url' => 'https://example.test/notice',
    ]]);

    $record = $catalog->resolve('openai', 'ft')->record;

    expect($record?->modelId)->toBe('my-fine-tune')
        ->and($record?->provider)->toBe('openai')
        ->and($record?->deprecationDate?->format('Y-m-d'))->toBe('2027-03-01')
        ->and($record?->suggestedReplacement)->toBe('openai:gpt-5')
        ->and($record?->inputPerMillion)->toBe(2.0)
        ->and($record?->outputPerMillion)->toBe(8.5)
        ->and($record?->cachedInputPerMillion)->toBe(0.5)
        ->and($record?->sourceUrl)->toBe('https://example.test/notice')
        ->and($record?->source)->toBe('config');
});

it('needs only a provider and a model', function (): void {
    $record = overrides([['provider' => 'openai', 'model' => 'x']])->resolve('openai', 'x')->record;

    expect($record?->deprecationDate)->toBeNull()->and($record?->inputPerMillion)->toBeNull();
});

it('accepts an explicit null retirement date', function (): void {
    $record = overrides([['provider' => 'openai', 'model' => 'x', 'retires_on' => null]])->resolve('openai', 'x')->record;

    expect($record?->deprecationDate)->toBeNull();
});

it('does not find a model that is not overridden', function (): void {
    expect(overrides([])->resolve('openai', 'x')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('has the name config', function (): void {
    expect(overrides([])->name())->toBe('config');
});

it('rejects a bad override', function (array $item, string $message): void {
    expect(fn () => overrides([$item]))->toThrow(CatalogException::class, $message);
})->with([
    'no provider' => [['model' => 'x'], 'needs a non-empty "provider" and "model"'],
    'no model' => [['provider' => 'openai'], 'needs a non-empty "provider" and "model"'],
    'empty model' => [['provider' => 'openai', 'model' => ''], 'needs a non-empty "provider" and "model"'],
    'bad date' => [['provider' => 'openai', 'model' => 'x', 'retires_on' => '01/03/2027'], 'retires_on'],
    'date is not a string' => [['provider' => 'openai', 'model' => 'x', 'retires_on' => 20270301], 'retires_on'],
    'negative price' => [['provider' => 'openai', 'model' => 'x', 'input_per_million' => -1], 'input_per_million'],
    'price is a string' => [['provider' => 'openai', 'model' => 'x', 'output_per_million' => '2'], 'output_per_million'],
    'aliases is a string' => [['provider' => 'openai', 'model' => 'x', 'aliases' => 'y'], 'aliases'],
    'alias is not a string' => [['provider' => 'openai', 'model' => 'x', 'aliases' => [1]], 'aliases'],
    'replacement is not a string' => [['provider' => 'openai', 'model' => 'x', 'replacement' => 5], 'replacement'],
]);

it('rejects an override that is not an array', function (): void {
    expect(fn () => overrides(['gpt-4o']))->toThrow(CatalogException::class, 'must be an array');
});

it('names the position of the bad override', function (): void {
    expect(fn () => overrides([['provider' => 'openai', 'model' => 'x'], ['provider' => 'openai']]))
        ->toThrow(CatalogException::class, 'overrides[1]');
});
