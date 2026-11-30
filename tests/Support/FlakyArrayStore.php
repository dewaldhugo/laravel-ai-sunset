<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Illuminate\Cache\ArrayStore;
use RuntimeException;

/**
 * An in-memory cache store whose decrement can be made to fail, to simulate a crash
 * between the database write and the subtraction in a buffered flush.
 */
final class FlakyArrayStore extends ArrayStore
{
    public bool $failDecrement = false;

    public function decrement($key, $value = 1)
    {
        if ($this->failDecrement) {
            throw new RuntimeException('The cache went away.');
        }

        return parent::decrement($key, $value);
    }
}
