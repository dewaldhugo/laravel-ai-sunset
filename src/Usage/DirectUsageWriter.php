<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Adds counts straight to the database.
 *
 * The normal case is one `UPDATE` that adds to the counters. Only the first request
 * of a day for a key needs an `INSERT`. The insert runs in its own transaction, which
 * becomes a savepoint when the app already has a transaction open. If two processes
 * race to insert the same row, one hits the unique index. The savepoint is rolled
 * back, so the app's own transaction (on Postgres, too) is not aborted, and the
 * count is added with a second `UPDATE`.
 *
 * It does not use `upsert()`, because adding to a column inside an upsert needs
 * different SQL on each database.
 */
class DirectUsageWriter implements UsageWriter
{
    public function __construct(private readonly UsageTable $table) {}

    public function write(UsageEvent $event): void
    {
        if ($event->counts() === []) {
            return;
        }

        $connection = $this->table->connection();

        if ($this->add($connection, $event) > 0) {
            return;
        }

        try {
            $connection->transaction(function () use ($connection, $event): void {
                $connection->table(UsageTable::NAME)->insert($this->row($event));
            });
        } catch (UniqueConstraintViolationException) {
            $this->add($connection, $event);
        }
    }

    /**
     * Add the counts to an existing row. Returns how many rows were changed.
     */
    private function add(Connection $connection, UsageEvent $event): int
    {
        // incrementEach() writes "column = column + amount" for each column, quoted by the database grammar.
        return $connection->table(UsageTable::NAME)
            ->where('key_hash', $event->keyHash())
            ->incrementEach($event->counts(), ['updated_at' => Carbon::now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(UsageEvent $event): array
    {
        $now = Carbon::now();

        return [
            'key_hash' => $event->keyHash(),
            ...$event->identity(),
            'requests' => $event->requests,
            'failures' => $event->failures,
            'not_found_failures' => $event->notFoundFailures,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
