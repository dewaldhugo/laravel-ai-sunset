<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Laravel\Ai\Messages\Message;

/**
 * What is remembered about one run between its start and its end.
 *
 * It holds the sampling decision, the start time, and the messages the SDK sent in the first step.
 * It lives in {@see CaptureState}, which is dropped when the run ends and at the end of each request or job.
 */
final class PendingCapture
{
    /**
     * @param  bool  $sampled  Whether the run was picked for capture.
     * @param  float  $startedAt  When the latest attempt started, in seconds with decimals.
     * @param  list<Message>|null  $sentMessages  The messages sent in step 0, when the SDK reported them.
     */
    public function __construct(
        public readonly string $agent,
        public readonly bool $sampled,
        public float $startedAt,
        public readonly float $createdAt,
        public ?array $sentMessages = null,
    ) {}
}
