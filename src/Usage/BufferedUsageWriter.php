<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use RuntimeException;
use Throwable;

/**
 * Counts in the cache, and writes to the database when {@see self::flush()} runs.
 *
 * How the counters stay correct without a database write on every request:
 *
 * - Each key has up to three counters in the cache. They are changed only with atomic
 *   increments and decrements.
 * - An index (one cache entry) lists every key that may hold a count. It is changed
 *   only while holding a lock, and a key is added to it whenever one of its counters
 *   moves from 0 to a positive number.
 * - A flush reads a counter, writes that amount to the database, and only then
 *   subtracts the same amount. Counts that arrive in between are kept.
 * - A key leaves the index only when, under the lock, all its counters are back to 0.
 *
 * Failure modes:
 *
 * - If the process stops after the database write but before the subtraction, the
 *   next flush writes the same amount again. The result is an overcount, never an undercount.
 * - If the cache or the lock fails while counting, the increment is undone and the
 *   count is written to the database directly.
 * - A counter lives for `usage.buffer.ttl` seconds (at least 25 hours). Keys include the
 *   day, so a counter is only active for one UTC day and cannot expire while in use,
 *   as long as the flush runs at least once a day.
 */
class BufferedUsageWriter implements UsageWriter
{
    /** The cache key of the index. */
    public const INDEX_KEY = 'sunset:usage:index';

    /** The name of the lock that protects the index. */
    public const LOCK_NAME = 'sunset:usage:lock';

    /** A counter must live at least this long, in seconds: one day plus a margin. */
    public const MINIMUM_TTL = 90000;

    /**
     * The cache counters of a row, by table column.
     *
     * @var array<string, string>
     */
    private const FIELDS = ['requests' => 'r', 'failures' => 'f', 'not_found_failures' => 'n'];

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly Config $config,
        private readonly DirectUsageWriter $direct,
    ) {}

    public function write(UsageEvent $event): void
    {
        $store = $this->store();

        if ($store === null) {
            $this->direct->write($event);

            return;
        }

        $applied = [];

        try {
            $moved = false;

            foreach ($event->counts() as $column => $amount) {
                $key = $this->counterKey($event->keyHash(), $column);

                $store->add($key, 0, $this->ttl());
                $value = $store->increment($key, $amount);

                if (! is_int($value)) {
                    throw new RuntimeException('The cache did not return a number for an increment.');
                }

                $applied[$key] = $amount;
                $moved = $moved || $value === $amount;
            }

            if ($moved) {
                $this->addToIndex($store, $event);
            }
        } catch (Throwable) {
            foreach ($applied as $key => $amount) {
                try {
                    $store->decrement($key, $amount);
                } catch (Throwable) {
                    // The count may now be too high. It is never too low.
                }
            }

            $this->direct->write($event);
        }
    }

    /**
     * Write every buffered count to the database. Returns how many rows were written.
     *
     * If the database fails, the exception is thrown and nothing that was not yet written is lost.
     */
    public function flush(): int
    {
        $store = $this->store();

        if ($store === null) {
            return 0;
        }

        $written = 0;

        foreach ($this->index($store) as $hash => $identity) {
            $counts = $this->readCounts($store, $hash);

            if (array_sum($counts) > 0) {
                $this->direct->write($this->eventFrom($identity, $counts));
                $written++;
            }

            $this->settle($store, $hash, $counts);
        }

        return $written;
    }

    /**
     * The cache store, or null when it cannot do atomic locks (and counting must go to the database).
     */
    private function store(): ?Repository
    {
        $name = $this->config->get('sunset.usage.buffer.store');
        $repository = $this->cache->store(is_string($name) ? $name : null);

        return $repository->getStore() instanceof LockProvider ? $repository : null;
    }

    private function ttl(): int
    {
        $ttl = $this->config->get('sunset.usage.buffer.ttl');

        return max(self::MINIMUM_TTL, is_numeric($ttl) ? (int) $ttl : 0);
    }

    private function lockWait(): int
    {
        $wait = $this->config->get('sunset.usage.buffer.lock_wait');

        return max(1, is_numeric($wait) ? (int) $wait : 5);
    }

    private function counterKey(string $hash, string $column): string
    {
        return 'sunset:usage:c:'.$hash.':'.self::FIELDS[$column];
    }

    /**
     * Run a callback while holding the index lock.
     *
     * @param  callable(): mixed  $callback
     */
    private function locked(Repository $store, callable $callback): mixed
    {
        /** @var LockProvider $provider */
        $provider = $store->getStore();

        return $provider->lock(self::LOCK_NAME, 10)->block($this->lockWait(), $callback);
    }

    private function addToIndex(Repository $store, UsageEvent $event): void
    {
        $this->locked($store, function () use ($store, $event): void {
            $index = $this->index($store);
            $index[$event->keyHash()] = $event->identity();
            $store->forever(self::INDEX_KEY, $index);
        });
    }

    /**
     * @return array<string, array{day: string, provider: string, model: string, resolved_model: string|null, agent: string|null}>
     */
    private function index(Repository $store): array
    {
        $index = $store->get(self::INDEX_KEY);

        /** @var array<string, array{day: string, provider: string, model: string, resolved_model: string|null, agent: string|null}> */
        return is_array($index) ? $index : [];
    }

    /**
     * @return array<string, int>
     */
    private function readCounts(Repository $store, string $hash): array
    {
        $counts = [];

        foreach (array_keys(self::FIELDS) as $column) {
            $value = $store->get($this->counterKey($hash, $column));
            $counts[$column] = is_numeric($value) ? max(0, (int) $value) : 0;
        }

        return $counts;
    }

    /**
     * Take the written amounts off the counters. Remove the key from the index only if every counter is back to zero.
     * This happens under the lock, so a key that is counted again is added to the index after, never lost.
     *
     * @param  array<string, int>  $written
     */
    private function settle(Repository $store, string $hash, array $written): void
    {
        $this->locked($store, function () use ($store, $hash, $written): void {
            $left = 0;

            foreach ($written as $column => $amount) {
                $key = $this->counterKey($hash, $column);

                if ($amount > 0) {
                    $value = $store->decrement($key, $amount);

                    // A counter that expired and was decremented goes below zero. Put it back to zero.
                    if (is_int($value) && $value < 0) {
                        $store->increment($key, -$value);
                    }
                }

                $current = $store->get($key);
                $left += is_numeric($current) ? max(0, (int) $current) : 0;
            }

            if ($left === 0) {
                $index = $this->index($store);
                unset($index[$hash]);
                $store->forever(self::INDEX_KEY, $index);
            }
        });
    }

    /**
     * @param  array{day: string, provider: string, model: string, resolved_model: string|null, agent: string|null}  $identity
     * @param  array<string, int>  $counts
     */
    private function eventFrom(array $identity, array $counts): UsageEvent
    {
        return (new UsageEvent(
            $identity['day'],
            $identity['provider'],
            $identity['model'],
            $identity['resolved_model'],
            $identity['agent'],
        ))->withCounts($counts['requests'], $counts['failures'], $counts['not_found_failures']);
    }
}
