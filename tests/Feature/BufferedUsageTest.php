<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\FlakyArrayStore;
use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use DewaldHugo\Sunset\Usage\BufferedUsageWriter;
use DewaldHugo\Sunset\Usage\DirectUsageWriter;
use DewaldHugo\Sunset\Usage\UsageEvent;
use DewaldHugo\Sunset\Usage\UsageTable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiManager;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Prompts\AgentPrompt;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.mode', 'buffered');
    config()->set('sunset.catalog.litellm.fetch', false);

    $this->migrateUsageTable();
});

function bufferedRequest(string $model = 'claude-haiku-4-5'): void
{
    TrackedAgent::fake(['ok']);
    TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: $model);
}

function bufferedFailure(): void
{
    TrackedAgent::fake([fn () => throw new RuntimeException('boom')]);

    try {
        TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');
    } catch (RuntimeException) {
        // Counted by the listener.
    }
}

function theEvent(string $model = 'claude-haiku-4-5'): UsageEvent
{
    return UsageEvent::make('2026-11-28', 'anthropic', $model, null, TrackedAgent::class, requests: 1);
}

function counter(string $column, ?UsageEvent $event = null): int
{
    $suffix = ['requests' => 'r', 'failures' => 'f', 'not_found_failures' => 'n'][$column];

    return (int) bufferStore()->get('sunset:usage:c:'.($event ?? theEvent())->keyHash().':'.$suffix, 0);
}

/**
 * The cache store that the buffer uses.
 */
function bufferStore(): Repository
{
    $name = config('sunset.usage.buffer.store');

    return Cache::store(is_string($name) ? $name : null);
}

function theIndex(): array
{
    return (array) bufferStore()->get(BufferedUsageWriter::INDEX_KEY, []);
}

function totalRequests(): int
{
    return (int) DB::table(UsageTable::NAME)->sum('requests');
}

it('counts in the cache and writes nothing to the database until the flush', function (): void {
    bufferedRequest();
    bufferedRequest();
    bufferedRequest();

    expect($this->usageRows())->toBe([])
        ->and(counter('requests'))->toBe(3)
        ->and(array_keys(theIndex()))->toBe([theEvent()->keyHash()]);

    $written = app(BufferedUsageWriter::class)->flush();

    $rows = $this->usageRows();

    expect($written)->toBe(1)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['model' => 'claude-haiku-4-5', 'agent' => TrackedAgent::class, 'requests' => 3, 'day' => '2026-11-28']);
});

it('does not defer anything in buffered mode, because counting in the cache is already cheap', function (): void {
    bufferedRequest();

    expect(count(app(DeferredCallbackCollection::class)))->toBe(0);
});

it('leaves the cache empty after a flush, and a second flush writes nothing', function (): void {
    bufferedRequest();

    app(BufferedUsageWriter::class)->flush();

    expect(counter('requests'))->toBe(0)
        ->and(theIndex())->toBe([])
        ->and(app(BufferedUsageWriter::class)->flush())->toBe(0)
        ->and(totalRequests())->toBe(1);
});

it('puts a key back in the index when it is counted again after a flush', function (): void {
    bufferedRequest();
    app(BufferedUsageWriter::class)->flush();

    bufferedRequest();
    bufferedRequest();

    expect(array_keys(theIndex()))->toBe([theEvent()->keyHash()]);

    app(BufferedUsageWriter::class)->flush();

    expect(totalRequests())->toBe(3)->and($this->usageRows())->toHaveCount(1);
});

it('keeps counts that arrive while a flush is writing to the database', function (): void {
    bufferedRequest();
    bufferedRequest();
    bufferedRequest();

    $arrived = false;

    // Two more requests arrive between the database write and the subtraction.
    DB::listen(function (QueryExecuted $query) use (&$arrived): void {
        if (! $arrived && str_contains($query->sql, UsageTable::NAME)) {
            $arrived = true;
            bufferedRequest();
            bufferedRequest();
        }
    });

    app(BufferedUsageWriter::class)->flush();

    // The first flush wrote 3. The 2 that arrived are still in the cache, and the key is still indexed.
    expect(totalRequests())->toBe(3)
        ->and(counter('requests'))->toBe(2)
        ->and(array_keys(theIndex()))->toBe([theEvent()->keyHash()]);

    app(BufferedUsageWriter::class)->flush();

    expect(totalRequests())->toBe(5)->and(theIndex())->toBe([])->and(counter('requests'))->toBe(0);
});

it('writes failures and not-found failures from their own counters', function (): void {
    bufferedFailure();
    bufferedFailure();
    event(new AgentFailed(
        'inv',
        new AgentPrompt(new TrackedAgent, 'x', [], app(AiManager::class)->textProvider('anthropic'), 'claude-haiku-4-5'),
        new RequestException(new Illuminate\Http\Client\Response(new Response(404, [], '{"error":{"code":"model_not_found"}}'))),
    ));

    app(BufferedUsageWriter::class)->flush();

    $row = $this->usageRows()[0];

    expect($row['requests'])->toBe(0)->and($row['failures'])->toBe(3)->and($row['not_found_failures'])->toBe(1);
});

it('keeps every count when the database fails during a flush, and writes it on the next one', function (): void {
    bufferedRequest();
    bufferedRequest();
    bufferedFailure();

    $this->dropUsageTable();

    expect(fn () => app(BufferedUsageWriter::class)->flush())->toThrow(QueryException::class);

    expect(counter('requests'))->toBe(2)->and(counter('failures'))->toBe(1)->and(array_keys(theIndex()))->toBe([theEvent()->keyHash()]);

    $this->migrateUsageTable();
    app(BufferedUsageWriter::class)->flush();

    $row = $this->usageRows()[0];

    expect($row['requests'])->toBe(2)->and($row['failures'])->toBe(1);
});

it('overcounts, and never undercounts, when the process stops between the database write and the subtraction', function (): void {
    Cache::extend('flaky', fn () => Cache::repository($GLOBALS['flaky-store'] = new FlakyArrayStore));
    config()->set('cache.stores.flaky', ['driver' => 'flaky']);
    config()->set('sunset.usage.buffer.store', 'flaky');

    bufferedRequest();
    bufferedRequest();
    bufferedRequest();

    // The database write succeeds, then the cache fails before the counters are reduced.
    $GLOBALS['flaky-store']->failDecrement = true;
    expect(fn () => app(BufferedUsageWriter::class)->flush())->toThrow(RuntimeException::class);

    expect(totalRequests())->toBe(3)->and(counter('requests'))->toBe(3);

    // The next flush writes the same 3 again. 3 requests were made, 6 are stored: too many, never too few.
    $GLOBALS['flaky-store']->failDecrement = false;
    app(BufferedUsageWriter::class)->flush();

    expect(totalRequests())->toBe(6)->and(totalRequests())->toBeGreaterThanOrEqual(3)->and(counter('requests'))->toBe(0);

    unset($GLOBALS['flaky-store']);
});

it('writes a count straight to the database, and does not also buffer it, when the lock cannot be taken', function (): void {
    config()->set('sunset.usage.buffer.lock_wait', 1);

    // The lock waits by sleeping and checking the clock. The clock is frozen in these tests, so sleeping moves it.
    Sleep::fake(syncWithCarbon: true);

    $lock = Cache::lock(BufferedUsageWriter::LOCK_NAME, 30);
    expect($lock->get())->toBeTrue();

    bufferedRequest();

    // The first count of a key needs the lock to enter the index. It could not, so it went to the database.
    expect(totalRequests())->toBe(1)->and(counter('requests'))->toBe(0)->and(theIndex())->toBe([]);

    $lock->release();

    app(BufferedUsageWriter::class)->flush();

    expect(totalRequests())->toBe(1);
});

it('removes index entries whose counters are gone, and writes nothing for them', function (): void {
    bufferedRequest();
    Cache::forget('sunset:usage:c:'.theEvent()->keyHash().':r');

    expect(array_keys(theIndex()))->toBe([theEvent()->keyHash()]);

    $written = app(BufferedUsageWriter::class)->flush();

    expect($written)->toBe(0)->and(theIndex())->toBe([])->and($this->usageRows())->toBe([]);
});

it('puts a counter that expired during a flush back to zero, and does not leave a negative number', function (): void {
    bufferedRequest();
    bufferedRequest();

    $expired = false;

    DB::listen(function (QueryExecuted $query) use (&$expired): void {
        if (! $expired && str_contains($query->sql, UsageTable::NAME)) {
            $expired = true;
            Cache::forget('sunset:usage:c:'.theEvent()->keyHash().':r');
        }
    });

    app(BufferedUsageWriter::class)->flush();

    expect(totalRequests())->toBe(2)->and(counter('requests'))->toBe(0)->and(theIndex())->toBe([]);
});

it('keeps separate counters for each model, and flushes them all', function (): void {
    bufferedRequest();
    bufferedRequest(model: 'claude-sonnet-5-5');
    bufferedRequest(model: 'claude-sonnet-5-5');

    expect(array_keys(theIndex()))->toHaveCount(2);

    $written = app(BufferedUsageWriter::class)->flush();

    expect($written)->toBe(2)->and($this->usageRows())->toHaveCount(2)->and(totalRequests())->toBe(3);
});

it('never lets a counter live for less than 25 hours', function (): void {
    $ttl = (new ReflectionMethod(BufferedUsageWriter::class, 'ttl'))->getClosure(app(BufferedUsageWriter::class));

    config()->set('sunset.usage.buffer.ttl', 60);
    expect($ttl())->toBe(90000);

    config()->set('sunset.usage.buffer.ttl', 172800);
    expect($ttl())->toBe(172800);

    config()->set('sunset.usage.buffer.ttl', null);
    expect($ttl())->toBe(90000);
});

it('flushes with the sunset:usage:flush command', function (): void {
    bufferedRequest();
    bufferedRequest(model: 'claude-sonnet-5-5');

    $this->artisan('sunset:usage:flush')->expectsOutputToContain('Flushed 2 usage row(s)')->assertSuccessful();

    expect(totalRequests())->toBe(2);
});

it('says there is nothing to flush in direct mode', function (): void {
    config()->set('sunset.usage.mode', 'direct');

    $this->artisan('sunset:usage:flush')->expectsOutputToContain('Nothing to flush')->assertSuccessful();
});

it('fails the flush command, and keeps the counts, when the table is missing', function (): void {
    bufferedRequest();
    $this->dropUsageTable();

    $this->artisan('sunset:usage:flush')->expectsOutputToContain('does not exist')->assertFailed();

    expect(counter('requests'))->toBe(1);
});

it('fails the flush command, and keeps the counts, when the database fails', function (): void {
    bufferedRequest();

    DB::listen(function (QueryExecuted $query): void {
        // Nothing to do: the failure below is raised by removing the table after the existence check.
    });

    $this->app->instance(BufferedUsageWriter::class, new class(app('cache'), app('config'), app(DirectUsageWriter::class)) extends BufferedUsageWriter
    {
        public function flush(): int
        {
            throw new RuntimeException('database is down');
        }
    });

    $this->artisan('sunset:usage:flush')->expectsOutputToContain('kept for the next run. database is down')->assertFailed();
});
