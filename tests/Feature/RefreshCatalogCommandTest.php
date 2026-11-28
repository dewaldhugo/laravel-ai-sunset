<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('refreshes the catalog and says how many models it holds', function (): void {
    Http::fake(['*' => Http::response($this->fixtureJson('catalog/litellm-mini.json'))]);

    $this->artisan('sunset:catalog:refresh')
        ->expectsOutputToContain('6 text models are now cached')
        ->assertSuccessful();

    expect(Cache::has(LiteLlmCatalog::CACHE_KEY))->toBeTrue();
});

it('fails with a clear message when the download fails', function (): void {
    Http::fake(['*' => Http::response('down', 502)]);

    $this->artisan('sunset:catalog:refresh')
        ->expectsOutputToContain('The catalog was not refreshed')
        ->expectsOutputToContain('bundled snapshot stays in use')
        ->assertFailed();
});

it('fails when fetching is turned off', function (): void {
    config()->set('sunset.catalog.litellm.fetch', false);

    $this->artisan('sunset:catalog:refresh')
        ->expectsOutputToContain('Fetching is turned off')
        ->assertFailed();

    Http::assertNothingSent();
});
