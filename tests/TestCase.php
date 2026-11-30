<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests;

use DewaldHugo\Sunset\SunsetServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Base class for tests that need a Laravel application.
 *
 * Any HTTP request that a test did not fake throws an exception, so the
 * suite can never reach the network by accident.
 */
abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, SunsetServiceProvider::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('logging.default', 'null');
    }

    /**
     * The path of a file in tests/Fixtures.
     */
    protected function fixture(string $path): string
    {
        return __DIR__.'/Fixtures/'.$path;
    }

    /**
     * The decoded body of a JSON fixture.
     *
     * @return array<string, mixed>
     */
    protected function fixtureJson(string $path): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($this->fixture($path)), true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
