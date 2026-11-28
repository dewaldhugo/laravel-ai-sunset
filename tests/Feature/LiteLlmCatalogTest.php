<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const LITELLM_URL = 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json';

/**
 * A fresh catalog object, as a new process would have.
 */
function freshCatalog(): LiteLlmCatalog
{
    app()->forgetInstance(LiteLlmCatalog::class);

    return app(LiteLlmCatalog::class);
}

it('downloads the list, then uses it', function (): void {
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    $catalog = freshCatalog();
    $resolution = $catalog->resolve('openai', 'gpt-4o');

    expect($resolution->record?->deprecationDate?->format('Y-m-d'))->toBe('2027-01-14')
        ->and($catalog->loadedFrom())->toBe('network');

    Http::assertSentCount(1);
});

it('sends a plain GET with no data about the app', function (): void {
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    freshCatalog()->resolve('openai', 'gpt-4o');

    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'GET'
            && $request->url() === LITELLM_URL
            && $request->body() === ''
            && ! $request->hasHeader('Authorization')
            && $request->header('User-Agent') === ['laravel-ai-sunset'];
    });
});

it('reuses the cached list in the next process', function (): void {
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    freshCatalog()->resolve('openai', 'gpt-4o');

    $second = freshCatalog();
    $second->resolve('openai', 'gpt-4o');

    expect($second->loadedFrom())->toBe('cache');
    Http::assertSentCount(1);
});

it('falls back to the bundled snapshot when the download fails', function (): void {
    Log::spy();
    Http::fake([LITELLM_URL => Http::response('server error', 500)]);

    $catalog = freshCatalog();

    expect($catalog->resolve('openai', 'gpt-4o')->isFound())->toBeTrue()
        ->and($catalog->loadedFrom())->toBe('snapshot');

    Log::shouldHaveReceived('warning')->once();
});

it('falls back when the connection fails', function (): void {
    Http::fake(fn () => throw new ConnectionException('Could not resolve host.'));

    $catalog = freshCatalog();

    expect($catalog->resolve('openai', 'gpt-4o')->isFound())->toBeTrue()
        ->and($catalog->loadedFrom())->toBe('snapshot');
});

it('falls back when the response is not JSON', function (): void {
    Http::fake([LITELLM_URL => Http::response('<html>nope</html>', 200)]);

    expect(freshCatalog()->loadedFrom())->toBe('snapshot');
});

it('falls back when the response has no text models', function (): void {
    Http::fake([LITELLM_URL => Http::response(['sample_spec' => [], 'x' => ['litellm_provider' => 'openai', 'mode' => 'embedding']])]);

    expect(freshCatalog()->loadedFrom())->toBe('snapshot');
});

it('does not retry a failed download until the backoff has passed', function (): void {
    Http::fake([LITELLM_URL => Http::response('down', 503)]);

    freshCatalog()->loadedFrom();
    freshCatalog()->loadedFrom();

    Http::assertSentCount(1);
});

it('never touches the network when fetching is turned off', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);

    $catalog = freshCatalog();

    expect($catalog->resolve('openai', 'gpt-4o')->isFound())->toBeTrue()
        ->and($catalog->loadedFrom())->toBe('snapshot');

    Http::assertNothingSent();
});

it('still works when the cache cannot be used', function (): void {
    config()->set('sunset.catalog.litellm.cache_store', 'a-store-that-does-not-exist');
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    $catalog = freshCatalog();

    expect($catalog->resolve('openai', 'gpt-4o')->isFound())->toBeTrue()
        ->and($catalog->loadedFrom())->toBe('network');
});

it('uses a custom snapshot file when one is configured', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);
    config()->set('sunset.catalog.litellm.snapshot_path', $this->fixture('catalog/custom-snapshot.json'));

    $catalog = freshCatalog();

    expect($catalog->resolve('openai', 'only-in-custom-snapshot')->isFound())->toBeTrue()
        ->and($catalog->resolve('openai', 'gpt-4o')->outcome)->toBe(ResolutionOutcome::NotFound);
});

it('throws when the snapshot file is missing', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);
    config()->set('sunset.catalog.litellm.snapshot_path', $this->fixture('catalog/does-not-exist.json'));

    freshCatalog()->resolve('openai', 'gpt-4o');
})->throws(CatalogException::class, 'could not be read');

it('refreshes the cache on demand', function (): void {
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    $count = freshCatalog()->refresh();

    expect($count)->toBe(6)
        ->and(Cache::get(LiteLlmCatalog::CACHE_KEY))->toBeArray()->toHaveCount(6);
});

it('replaces a stale cached list when refreshed', function (): void {
    Cache::put(LiteLlmCatalog::CACHE_KEY, ['old-model' => ['litellm_provider' => 'openai', 'mode' => 'chat']], 3600);
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    $catalog = freshCatalog();
    $catalog->refresh();

    expect($catalog->resolve('openai', 'old-model')->outcome)->toBe(ResolutionOutcome::NotFound)
        ->and($catalog->resolve('openai', 'gpt-4o')->isFound())->toBeTrue();
});

it('clears the failure marker after a good refresh', function (): void {
    Cache::put(LiteLlmCatalog::FAILURE_KEY, true, 300);
    Http::fake([LITELLM_URL => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    freshCatalog()->refresh();

    expect(Cache::has(LiteLlmCatalog::FAILURE_KEY))->toBeFalse();
});

it('refuses to refresh when fetching is off', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);

    freshCatalog()->refresh();
})->throws(CatalogException::class, 'Fetching is turned off');

it('throws on refresh when the download fails', function (): void {
    Http::fake([LITELLM_URL => Http::response('nope', 500)]);

    freshCatalog()->refresh();
})->throws(CatalogException::class, 'HTTP status 500');

it('is named litellm', function (): void {
    expect(freshCatalog()->name())->toBe('litellm');
});
