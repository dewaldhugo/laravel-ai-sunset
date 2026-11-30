<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Support;

use Psr\Log\LoggerInterface;

/**
 * Logs each warning once per process, so a problem that repeats on every request does not flood the log.
 */
class WarnOnce
{
    /** @var array<string, true> */
    private array $warned = [];

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * Log the message as a warning, unless the same key was warned about before in this process.
     */
    public function warn(string $key, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }

        $this->warned[$key] = true;
        $this->logger->warning($message);
    }
}
