<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Illuminate\Support\Carbon;

/**
 * Per-request state of capture: whether capture is switched off by `Sunset::withoutCapture()`, and the runs in progress.
 *
 * This class is bound as SCOPED in the container, so Laravel creates a fresh one for each request
 * (also under Octane) and for each queue job, and drops the old one. Code must therefore ask the
 * container for it each time and never keep it in a property of a long-lived object.
 *
 * Two more limits keep it small even if a run never ends (for example, a stream that is not read to the end):
 * an entry older than 15 minutes is dropped when a new one is added, and there are at most 256 entries.
 */
final class CaptureState
{
    /** The most runs that are remembered at once. */
    public const MAX_ENTRIES = 256;

    /** How long, in seconds, a run is remembered. */
    public const MAX_AGE = 900.0;

    private int $suppressed = 0;

    /** @var array<string, PendingCapture> */
    private array $pending = [];

    /**
     * Switch capture off until the matching call to {@see self::release()}.
     */
    public function suppress(): void
    {
        $this->suppressed++;
    }

    /**
     * Undo one call to {@see self::suppress()}.
     */
    public function release(): void
    {
        $this->suppressed = max(0, $this->suppressed - 1);
    }

    /**
     * Whether capture is switched off right now.
     */
    public function isSuppressed(): bool
    {
        return $this->suppressed > 0;
    }

    /**
     * The run with this invocation id, if it is remembered.
     */
    public function get(string $invocationId): ?PendingCapture
    {
        return $this->pending[$invocationId] ?? null;
    }

    /**
     * Remember a run.
     */
    public function begin(string $invocationId, PendingCapture $pending): void
    {
        $this->sweep($pending->createdAt);

        while (count($this->pending) >= self::MAX_ENTRIES) {
            unset($this->pending[array_key_first($this->pending)]);
        }

        $this->pending[$invocationId] = $pending;
    }

    /**
     * Remove a run, and return it.
     */
    public function take(string $invocationId): ?PendingCapture
    {
        $pending = $this->pending[$invocationId] ?? null;

        unset($this->pending[$invocationId]);

        return $pending;
    }

    /**
     * How many runs are remembered.
     */
    public function count(): int
    {
        return count($this->pending);
    }

    /**
     * The current time in seconds, with decimals. Uses Carbon, so tests can move it.
     */
    public static function now(): float
    {
        return (float) Carbon::now()->format('U.u');
    }

    private function sweep(float $now): void
    {
        foreach ($this->pending as $id => $pending) {
            if ($now - $pending->createdAt > self::MAX_AGE) {
                unset($this->pending[$id]);
            }
        }
    }
}
