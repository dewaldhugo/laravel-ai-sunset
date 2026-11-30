<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use DewaldHugo\Sunset\Support\CounterRow;
use Illuminate\Support\Carbon;

/**
 * Adds counts straight to the database.
 *
 * See {@see CounterRow} for how a count is added, how the first count of a key is inserted,
 * and why an insert race cannot abort the app's own transaction. It does not use `upsert()`,
 * because adding to a column inside an upsert needs different SQL on each database.
 */
class DirectUsageWriter implements UsageWriter
{
    public function __construct(private readonly UsageTable $table) {}

    public function write(UsageEvent $event): void
    {
        if ($event->counts() === []) {
            return;
        }

        $now = Carbon::now();

        CounterRow::add($this->table->connection(), UsageTable::NAME, $event->keyHash(), $event->counts(), [
            'key_hash' => $event->keyHash(),
            ...$event->identity(),
            'requests' => $event->requests,
            'failures' => $event->failures,
            'not_found_failures' => $event->notFoundFailures,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
