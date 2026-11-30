<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests;

use DewaldHugo\Sunset\SunsetServiceProvider;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Base class for tests that need a Laravel application.
 *
 * Any HTTP request that a test did not fake throws an exception, so the
 * suite can never reach the network by accident.
 *
 * Tests use an in-memory SQLite database. Set SUNSET_TEST_DB to "mysql" or "pgsql"
 * (with DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD) to run the
 * tests marked with the "database" group on a real server.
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

        $driver = getenv('SUNSET_TEST_DB') ?: 'sqlite';

        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            $app['config']->set('database.default', $driver);
            $app['config']->set("database.connections.{$driver}", [
                'driver' => $driver,
                'host' => getenv('DB_HOST') ?: '127.0.0.1',
                'port' => getenv('DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
                'database' => getenv('DB_DATABASE') ?: 'sunset',
                'username' => getenv('DB_USERNAME') ?: 'root',
                'password' => getenv('DB_PASSWORD') ?: '',
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'collation' => $driver === 'mysql' ? 'utf8mb4_unicode_ci' : null,
                'prefix' => '',
                'schema' => 'public',
            ]);
        }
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

    /**
     * Create the usage table from the package's migration, starting from a clean table.
     */
    protected function migrateUsageTable(): void
    {
        $migration = require dirname(__DIR__).'/database/migrations/create_sunset_model_usage_table.php.stub';

        $migration->down();
        $migration->up();

        $this->app->make(UsageTable::class)->forget();
    }

    /**
     * Remove the usage table.
     */
    protected function dropUsageTable(): void
    {
        $migration = require dirname(__DIR__).'/database/migrations/create_sunset_model_usage_table.php.stub';

        $migration->down();

        $this->app->make(UsageTable::class)->forget();
    }

    /**
     * Every row of the usage table, as arrays, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function usageRows(): array
    {
        return DB::table(UsageTable::NAME)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }
}
