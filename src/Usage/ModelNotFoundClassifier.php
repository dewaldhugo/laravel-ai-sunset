<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Decides whether a failed request clearly means "this model does not exist (any more)".
 *
 * The classifier is conservative. A wrong "yes" would blame a healthy model, so when in
 * doubt it says no, and the failure is still counted as an ordinary failure. It says yes only when:
 *
 * 1. the provider answered with HTTP 404 and a JSON body that has an `error` entry
 *    (a provider-level "not found", not a routing 404 from a wrong URL or a proxy), or
 * 2. the error body carries a known "model not found" code, in `error.code`, `error.type`,
 *    `code` or `type`, whatever the HTTP status, or
 * 3. an AWS error has the code `ResourceNotFoundException`.
 *
 * The exception and the exceptions it wraps (up to six levels) are checked. Messages are
 * never matched, because wording changes between providers and versions.
 */
final class ModelNotFoundClassifier
{
    /**
     * Error codes that mean the model is unknown or retired, compared in lower case.
     *
     * - `model_not_found`: OpenAI and OpenAI-compatible providers such as Groq
     * - `model_decommissioned`: Groq, for retired models
     * - `not_found_error`: Anthropic
     * - `deploymentnotfound`: Azure OpenAI
     * - `invalid_model`: Mistral
     * - `resourcenotfoundexception`: AWS Bedrock
     *
     * @var list<string>
     */
    private const CODES = [
        'model_not_found',
        'model_decommissioned',
        'not_found_error',
        'deploymentnotfound',
        'invalid_model',
        'resourcenotfoundexception',
    ];

    private const MAX_DEPTH = 6;

    /**
     * Whether the exception clearly means the model is unknown or retired.
     */
    public function isModelNotFound(Throwable $exception): bool
    {
        $depth = 0;

        for ($current = $exception; $current !== null && $depth < self::MAX_DEPTH; $current = $current->getPrevious(), $depth++) {
            if ($this->matches($current)) {
                return true;
            }
        }

        return false;
    }

    private function matches(Throwable $exception): bool
    {
        if ($exception instanceof RequestException && $exception->response !== null) {
            return $this->matchesResponse($exception->response->status(), $exception->response->json());
        }

        // The AWS SDK is optional, so it is detected by its methods and not by its classes.
        if (method_exists($exception, 'getAwsErrorCode')) {
            $code = $exception->getAwsErrorCode();

            return is_string($code) && in_array(strtolower($code), self::CODES, true);
        }

        return false;
    }

    private function matchesResponse(int $status, mixed $body): bool
    {
        if (! is_array($body) || $body === []) {
            return false;
        }

        if ($status === 404 && array_key_exists('error', $body)) {
            return true;
        }

        foreach ($this->codesIn($body) as $code) {
            if (in_array(strtolower($code), self::CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return list<string>
     */
    private function codesIn(array $body): array
    {
        $error = $body['error'] ?? null;
        $candidates = [$body['code'] ?? null, $body['type'] ?? null];

        if (is_array($error)) {
            $candidates[] = $error['code'] ?? null;
            $candidates[] = $error['type'] ?? null;
        }

        return array_values(array_filter($candidates, 'is_string'));
    }
}
