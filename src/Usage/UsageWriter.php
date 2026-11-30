<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

/**
 * Adds a usage count to the store. Implementations are the direct database writer and the cache buffer.
 */
interface UsageWriter
{
    /**
     * Add the counts of the event to its row.
     */
    public function write(UsageEvent $event): void;
}
