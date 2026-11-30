<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use DewaldHugo\Sunset\Enums\SkipReason;
use DewaldHugo\Sunset\Redaction\RedactionPipeline;
use DewaldHugo\Sunset\Support\WarnOnce;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Saves a capture. This is the only place where captured content reaches the database, and the order is fixed:
 *
 * 1. Redact every field with the whole pipeline.
 * 2. Cut each field to `capture.max_field_kb`. (After redaction, so that no half of a card number or an
 *    email address is left at the cut.)
 * 3. Encrypt the content columns and save.
 *
 * It never throws. If saving fails, the failure is counted as a skipped capture and logged once.
 */
class CaptureRecorder
{
    public function __construct(
        private readonly Container $container,
        private readonly Truncator $truncator,
        private readonly CaptureTable $table,
        private readonly SkipRecorder $skips,
        private readonly Config $config,
        private readonly WarnOnce $warnings,
    ) {}

    public function persist(CaptureSnapshot $snapshot): void
    {
        try {
            if (! $this->table->exists()) {
                $this->warnings->warn('capture-table', 'Sunset capture is on, but the "'.CapturedRequest::TABLE.'" table does not exist, so nothing is captured. Run: php artisan vendor:publish --tag=sunset-migrations && php artisan migrate. Or turn capture off by setting capture.sample_rate to 0.');

                return;
            }

            // Built only now, so that a wrong redactor in the config is reported here, and not while Laravel builds the listener.
            $redacted = $this->container->make(RedactionPipeline::class)->run($snapshot->content);
            [$content, $truncated] = $this->truncator->apply($redacted->fields, $this->maxBytes());

            (new CapturedRequest)->forceFill([
                'invocation_id' => $snapshot->invocationId,
                'parent_invocation_id' => $snapshot->parentInvocationId,
                'agent' => $snapshot->agent,
                'provider' => $snapshot->provider,
                'model' => $snapshot->model,
                'resolved_model' => $snapshot->resolvedModel,
                'captured_at' => $snapshot->capturedAt,
                'subject_hash' => $snapshot->subjectHash,
                'latency_ms' => $snapshot->latencyMs,
                'input_tokens' => $snapshot->inputTokens,
                'output_tokens' => $snapshot->outputTokens,
                'cache_read_tokens' => $snapshot->cacheReadTokens,
                'tool_call_count' => $snapshot->toolCallCount,
                'has_structured_output' => $snapshot->hasStructuredOutput,
                'truncated' => $truncated,
                'redaction_count' => $redacted->replacements,
                'instructions_source' => $snapshot->instructionsSource,
                'schema_version' => CapturedRequest::SCHEMA_VERSION,
                'instructions' => $content['instructions'] ?? null,
                'messages' => $content['messages'] ?? null,
                'tools' => $content['tools'] ?? null,
                'tool_calls' => $content['tool_calls'] ?? null,
                'output_schema' => $content['output_schema'] ?? null,
                'response' => $content['response'] ?? null,
            ])->save();
        } catch (Throwable $throwable) {
            $this->warnings->warn('capture-write', 'Sunset could not save a capture: '.$throwable->getMessage());
            $this->skips->record($snapshot->agent, SkipReason::CaptureError);
        }
    }

    private function maxBytes(): int
    {
        $kilobytes = $this->config->get('sunset.capture.max_field_kb', 64);

        return max(1, is_numeric($kilobytes) ? (int) $kilobytes : 64) * 1024;
    }
}
