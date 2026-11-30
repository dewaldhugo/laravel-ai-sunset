<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests;

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\SunsetServiceProvider;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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

        // Older versions of Testbench do not set an app key. Capture encrypts with it, so tests need one.
        $app['config']->set('app.cipher', 'AES-256-CBC');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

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

    /** @var array<string, Migration> */
    private static array $migrations = [];

    /**
     * A migration stub of the package. Each stub is read once, because every read makes a new class.
     */
    protected static function migration(string $name): Migration
    {
        return self::$migrations[$name] ??= require dirname(__DIR__).'/database/migrations/'.$name.'.php.stub';
    }

    /**
     * Create the usage table from the package's migration, starting from a clean table.
     */
    protected function migrateUsageTable(): void
    {
        $migration = self::migration('create_sunset_model_usage_table');

        $migration->down();
        $migration->up();

        $this->app->make(UsageTable::class)->forget();
    }

    /**
     * Remove the usage table.
     */
    protected function dropUsageTable(): void
    {
        $migration = self::migration('create_sunset_model_usage_table');

        $migration->down();

        $this->app->make(UsageTable::class)->forget();
    }

    /**
     * Create the capture tables from the package's migration, starting from clean tables, and turn capture on
     * in a way that suits tests: every request is captured, the daily cap is counted in the test cache,
     * and nothing is deferred.
     */
    protected function migrateCaptureTables(float $rate = 1.0): void
    {
        $migration = self::migration('create_sunset_captures_table');

        $migration->down();
        $migration->up();

        config()->set('sunset.capture.sample_rate', $rate);
        config()->set('sunset.capture.defer', false);
        config()->set('sunset.capture.atomic_cache_stores', [ArrayStore::class]);

        $this->app->make(CaptureTable::class)->forget();
        $this->app->make(SkipTable::class)->forget();
    }

    /**
     * Remove the capture tables.
     */
    protected function dropCaptureTables(): void
    {
        $migration = self::migration('create_sunset_captures_table');

        $migration->down();

        $this->app->make(CaptureTable::class)->forget();
        $this->app->make(SkipTable::class)->forget();
    }

    /**
     * The raw rows of the captures table: the content columns are still encrypted.
     *
     * @return list<array<string, mixed>>
     */
    protected function rawCaptures(): array
    {
        return DB::table(CapturedRequest::TABLE)->orderBy('captured_at')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    /**
     * The captures as models, decrypted, oldest first.
     *
     * @return list<CapturedRequest>
     */
    protected function captures(): array
    {
        return CapturedRequest::query()->orderBy('captured_at')->orderBy('id')->get()->all();
    }

    /**
     * Add a capture row by hand, without content. Returns its id.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function insertCapture(array $attributes = []): string
    {
        $id = (string) Str::ulid();

        DB::table(CapturedRequest::TABLE)->insert([
            'id' => $id,
            'invocation_id' => 'inv-'.$id,
            'agent' => 'App\Ai\SomeAgent',
            'provider' => 'anthropic',
            'model' => 'claude-haiku-4-5',
            'captured_at' => '2026-11-28 11:00:00',
            ...$attributes,
        ]);

        return $id;
    }

    /**
     * Skip counts as `agent|reason => count`.
     *
     * @return array<string, int>
     */
    protected function skipCounts(): array
    {
        $counts = [];

        foreach (DB::table(SkipTable::NAME)->get() as $row) {
            $counts[$row->agent.'|'.$row->reason] = (int) $row->skipped;
        }

        return $counts;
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
