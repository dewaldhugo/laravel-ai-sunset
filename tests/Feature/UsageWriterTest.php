<?php

declare(strict_types=1);

use DewaldHugo\Sunset\Tests\Support\TrackedAgent;
use DewaldHugo\Sunset\Usage\DirectUsageWriter;
use DewaldHugo\Sunset\Usage\UsageEvent;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

pest()->group('database');

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-28 12:00:00');
    config()->set('sunset.usage.defer', false);

    $this->migrateUsageTable();
    $this->writer = $this->app->make(DirectUsageWriter::class);
});

function usageEvent(int $requests = 1, int $failures = 0, int $notFound = 0, string $model = 'claude-haiku-4-5', ?string $resolved = null): UsageEvent
{
    return UsageEvent::make('2026-11-28', 'anthropic', $model, $resolved, TrackedAgent::class, $requests, $failures, $notFound);
}

/**
 * Act like a second process: after our UPDATE found no row, another request inserts that row first.
 * The competing row is inserted outside the savepoint of the writer, as a real second connection would.
 */
function raceOnFirstInsert(UsageEvent $competitor): void
{
    $raced = false;

    DB::listen(function (QueryExecuted $query) use (&$raced, $competitor): void {
        if ($raced || ! str_starts_with(strtolower($query->sql), 'update') || ! str_contains($query->sql, UsageTable::NAME)) {
            return;
        }

        $raced = true;

        DB::table(UsageTable::NAME)->insert([
            'key_hash' => $competitor->keyHash(),
            ...$competitor->identity(),
            'requests' => $competitor->requests,
            'failures' => 0,
            'not_found_failures' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });
}

it('inserts a row for the first request and adds to it afterwards', function (): void {
    $this->writer->write(usageEvent());
    $this->writer->write(usageEvent());
    $this->writer->write(usageEvent(requests: 0, failures: 1));
    $this->writer->write(usageEvent(requests: 0, failures: 1, notFound: 1));

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['requests'])->toBe(2)
        ->and($rows[0]['failures'])->toBe(2)
        ->and($rows[0]['not_found_failures'])->toBe(1);
});

it('does nothing for an event without counts', function (): void {
    $this->writer->write(usageEvent(requests: 0));

    expect($this->usageRows())->toBe([]);
});

it('writes several counters in one statement', function (): void {
    $this->writer->write(usageEvent());

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->writer->write(usageEvent(requests: 3, failures: 2, notFound: 1));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($this->usageRows()[0])->toMatchArray(['requests' => 4, 'failures' => 2, 'not_found_failures' => 1]);
});

it('refreshes updated_at and keeps created_at', function (): void {
    $this->writer->write(usageEvent());

    Carbon::setTestNow('2026-11-28 15:30:00');
    $this->writer->write(usageEvent());

    $row = $this->usageRows()[0];

    expect($row['created_at'])->toStartWith('2026-11-28 12:00:00')->and($row['updated_at'])->toStartWith('2026-11-28 15:30:00');
});

it('cuts values that are too long for their column, and still finds the same row again', function (): void {
    $long = str_repeat('m', 400);

    $this->writer->write(usageEvent(model: $long));
    $this->writer->write(usageEvent(model: $long));

    $rows = $this->usageRows();

    expect($rows)->toHaveCount(1)->and(strlen($rows[0]['model']))->toBe(255)->and($rows[0]['requests'])->toBe(2);
});

it('counts requests that race to insert the same row, without losing one', function (): void {
    raceOnFirstInsert(usageEvent());

    $this->writer->write(usageEvent());

    $rows = $this->usageRows();

    // One request came from the competing process, and one from this writer.
    expect($rows)->toHaveCount(1)->and($rows[0]['requests'])->toBe(2);
});

it('does the insert inside a savepoint when the app already has a transaction open', function (): void {
    $levels = [];
    Event::listen(TransactionBeginning::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    DB::transaction(function (): void {
        $this->writer->write(usageEvent());
    });

    // Level 1 is the app's transaction. Level 2 is the savepoint around the insert.
    expect($levels)->toBe([1, 2]);
});

it('keeps the app transaction usable and committed when an insert race happens inside it (defer off)', function (): void {
    // On Postgres a failed statement aborts the whole transaction, unless it ran inside a savepoint.
    // This test fails there, with "current transaction is aborted", if the savepoint is removed.
    config()->set('sunset.usage.defer', false);

    raceOnFirstInsert(usageEvent());

    DB::transaction(function (): void {
        TrackedAgent::fake(['ok']);
        TrackedAgent::make()->prompt('hello', provider: 'anthropic', model: 'claude-haiku-4-5');

        // The app's own work carries on after the usage write, in the same transaction.
        expect(DB::table(UsageTable::NAME)->count())->toBe(1);
        DB::table(UsageTable::NAME)->insert([
            'key_hash' => str_repeat('a', 40), 'day' => '2026-11-28', 'provider' => 'app', 'model' => 'own-work',
            'requests' => 5, 'failures' => 0, 'not_found_failures' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $rows = $this->usageRows();

    expect(DB::transactionLevel())->toBe(0)
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]['requests'])->toBe(2)
        ->and($rows[1]['model'])->toBe('own-work');
});

it('rolls the usage write back with the app transaction, and does not break it', function (): void {
    try {
        DB::transaction(function (): void {
            $this->writer->write(usageEvent());

            throw new RuntimeException('the app decided to roll back');
        });
    } catch (RuntimeException) {
        // Expected.
    }

    expect($this->usageRows())->toBe([]);
});

it('can write to a separate connection, outside the app transaction', function (): void {
    config()->set('sunset.usage.connection', config('database.default'));
    $this->app->forgetInstance(UsageTable::class);
    $this->app->forgetInstance(DirectUsageWriter::class);

    $this->app->make(DirectUsageWriter::class)->write(usageEvent());

    expect($this->usageRows())->toHaveCount(1);
});
