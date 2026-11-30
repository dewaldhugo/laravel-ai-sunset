<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\ChainCatalog;
use DewaldHugo\Sunset\Catalog\ConfigOverrideCatalog;
use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use DewaldHugo\Sunset\Catalog\ModelResolution;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use Illuminate\Support\Facades\Http;

class HostedStyleCatalog implements CatalogSource
{
    public function name(): string
    {
        return 'hosted-style';
    }

    public function resolve(string $provider, string $modelId): ModelResolution
    {
        return ModelResolution::ambiguous(['a', 'b']);
    }
}

it('merges the package config', function (): void {
    expect(config('sunset.catalog.chain'))->toBe(['config', 'litellm'])
        ->and(config('sunset.catalog.litellm.cache_ttl'))->toBe(86400)
        ->and(config('sunset.catalog.litellm.fetch'))->toBeTrue()
        ->and(config('sunset.cloud'))->toBeNull();
});

it('registers the refresh command', function (): void {
    expect(array_keys(Artisan::all()))->toContain('sunset:catalog:refresh');
});

it('binds CatalogSource to a chain of config then litellm', function (): void {
    $catalog = app(CatalogSource::class);

    expect($catalog)->toBeInstanceOf(ChainCatalog::class)
        ->and($catalog->sources()[0])->toBeInstanceOf(ConfigOverrideCatalog::class)
        ->and($catalog->sources()[1])->toBeInstanceOf(LiteLlmCatalog::class);
});

it('puts config overrides ahead of the litellm list', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);
    config()->set('sunset.catalog.overrides', [
        ['provider' => 'openai', 'model' => 'gpt-4o', 'retires_on' => '2026-12-24', 'replacement' => 'openai:gpt-5'],
    ]);

    $record = app(CatalogSource::class)->resolve('openai', 'gpt-4o')->record;

    expect($record?->source)->toBe('config')
        ->and($record?->deprecationDate?->format('Y-m-d'))->toBe('2026-12-24');
});

it('lets a custom source be placed first in the chain', function (): void {
    config()->set('sunset.catalog.chain', [HostedStyleCatalog::class, 'config', 'litellm']);

    $resolution = app(CatalogSource::class)->resolve('openai', 'gpt-4o');

    expect($resolution->outcome)->toBe(ResolutionOutcome::Ambiguous);
});

it('rejects a chain entry it does not understand', function (): void {
    config()->set('sunset.catalog.chain', ['config', 'something-else']);

    app(CatalogSource::class);
})->throws(CatalogException::class, 'sunset.catalog.chain may only contain');

it('rejects a chain class that is not a CatalogSource', function (): void {
    config()->set('sunset.catalog.chain', [stdClass::class]);

    app(CatalogSource::class);
})->throws(CatalogException::class);

it('makes no network call just by being booted', function (): void {
    app(CatalogSource::class);

    Http::assertNothingSent();
});
