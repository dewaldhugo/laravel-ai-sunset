<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Carbon\CarbonImmutable;

/**
 * Everything about one run that is read from the SDK while the request is still going on.
 *
 * It is raw: nothing has been redacted yet. It is never stored. It is handed to the recorder,
 * which redacts it, cuts it to size and only then saves it.
 */
final readonly class CaptureSnapshot
{
    /**
     * @param  'sent'|'recomputed'|'none'  $instructionsSource  Whether the instructions are exactly what was sent, or were asked for again.
     * @param  array{instructions: string|null, messages: list<array<string, mixed>>, tools: list<array<string, mixed>>, tool_calls: array<string, mixed>, output_schema: array<string, mixed>|null, response: array<string, mixed>}  $content
     */
    public function __construct(
        public string $invocationId,
        public ?string $parentInvocationId,
        public string $agent,
        public string $provider,
        public string $model,
        public ?string $resolvedModel,
        public CarbonImmutable $capturedAt,
        public int $latencyMs,
        public int $inputTokens,
        public int $outputTokens,
        public ?int $cacheReadTokens,
        public ?string $subjectHash,
        public string $instructionsSource,
        public int $toolCallCount,
        public bool $hasStructuredOutput,
        public array $content,
    ) {}
}
