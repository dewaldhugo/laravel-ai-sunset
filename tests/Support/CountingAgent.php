<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * An agent that counts how many times its instructions are asked for, and can fail on the second call.
 */
class CountingAgent implements Agent
{
    use Promptable;

    public static int $instructionCalls = 0;

    public static bool $failAfterFirstCall = false;

    public static function reset(): void
    {
        self::$instructionCalls = 0;
        self::$failAfterFirstCall = false;
    }

    public function instructions(): Stringable|string
    {
        self::$instructionCalls++;

        if (self::$failAfterFirstCall && self::$instructionCalls > 1) {
            throw new \RuntimeException('The instructions depend on state that is gone.');
        }

        return 'Instructions for call number '.self::$instructionCalls.'.';
    }
}
