<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Adds to counters in an aggregate row, or creates the row.
 *
 * The normal case is one `UPDATE` that adds to the counters. Only the first count of a
 * key needs an `INSERT`. The insert runs in its own transaction, which becomes a
 * savepoint when the app already has a transaction open. If two processes race to
 * insert the same row, one hits the unique index. The savepoint is rolled back, so the
 * app's own transaction (on Postgres, too) is not aborted, and the count is added with
 * a second `UPDATE`.
 *
 * The table needs a unique `key_hash` column and an `updated_at` column.
 */
final class CounterRow
{
    /**
     * @param  array<string, int>  $increments  Column name to the amount to add.
     * @param  array<string, mixed>  $row  The complete row to insert when none exists yet.
     */
    public static function add(Connection $connection, string $table, string $keyHash, array $increments, array $row): void
    {
        if ($increments === []) {
            return;
        }

        if (self::increment($connection, $table, $keyHash, $increments) > 0) {
            return;
        }

        try {
            $connection->transaction(function () use ($connection, $table, $row): void {
                $connection->table($table)->insert($row);
            });
        } catch (UniqueConstraintViolationException) {
            self::increment($connection, $table, $keyHash, $increments);
        }
    }

    /**
     * @param  array<string, int>  $increments
     */
    private static function increment(Connection $connection, string $table, string $keyHash, array $increments): int
    {
        // incrementEach() writes "column = column + amount" for each column, quoted by the database grammar.
        return $connection->table($table)
            ->where('key_hash', $keyHash)
            ->incrementEach($increments, ['updated_at' => Carbon::now()]);
    }
}
