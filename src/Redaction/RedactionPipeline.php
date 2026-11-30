<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction;

use DewaldHugo\Sunset\Contracts\Redactor;

/**
 * Runs the redactors over every piece of text in a capture.
 *
 * - Every string is passed through every redactor, in order.
 * - A string that is valid JSON is decoded, redacted piece by piece, and encoded again,
 *   because tool results are often JSON text.
 * - A value under a sensitive key is replaced in full, whatever it contains. A key is
 *   sensitive when it contains one of the configured words, ignoring letter case, so
 *   `user_PASSWORD` and `X-Api-Key` both match `password` and `api-key`. Only strings and
 *   arrays are replaced. Numbers, booleans and null are kept, so a field such as
 *   `max_tokens: 100` stays meaningful.
 *
 * One {@see RedactionContext} is used for the whole capture. A fresh one is made for each
 * call to {@see self::run()}.
 */
final class RedactionPipeline
{
    /** The text that replaces a value under a sensitive key. */
    public const SCRUBBED = '[REDACTED]';

    /** How deep JSON inside JSON inside JSON is followed. */
    private const MAX_JSON_DEPTH = 6;

    /** @var list<string> */
    private array $sensitiveKeys;

    /**
     * @param  list<Redactor>  $redactors
     * @param  list<string>  $sensitiveKeys  Words that mark a key as sensitive, for example "password".
     */
    public function __construct(private readonly array $redactors, array $sensitiveKeys = [])
    {
        $this->sensitiveKeys = array_values(array_filter(array_map(
            static fn (string $key): string => strtolower(trim($key)),
            $sensitiveKeys,
        ), static fn (string $key): bool => $key !== ''));
    }

    /**
     * Redact the fields of one capture.
     *
     * @param  array<string, mixed>  $fields
     */
    public function run(array $fields): RedactionResult
    {
        $context = new RedactionContext;

        /** @var array<string, mixed> $redacted */
        $redacted = $this->walk($fields, $context, 0);

        return new RedactionResult($redacted, $context->replacements());
    }

    /**
     * Redact a single piece of text with a new context. Useful in tests and for checking a redactor.
     */
    public function redactText(string $text): string
    {
        return $this->string($text, new RedactionContext, 0);
    }

    private function walk(mixed $value, RedactionContext $context, int $jsonDepth): mixed
    {
        if (is_string($value)) {
            return $this->string($value, $context, $jsonDepth);
        }

        if (! is_array($value)) {
            return $value;
        }

        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key) && (is_array($item) || (is_string($item) && $item !== ''))) {
                $context->noteReplacement();
                $result[$key] = self::SCRUBBED;

                continue;
            }

            $result[$key] = $this->walk($item, $context, $jsonDepth);
        }

        return $result;
    }

    private function string(string $value, RedactionContext $context, int $jsonDepth): string
    {
        $trimmed = ltrim($value);

        if ($jsonDepth < self::MAX_JSON_DEPTH && $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                $encoded = json_encode(
                    $this->walk($decoded, $context, $jsonDepth + 1),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
                );

                if ($encoded !== false) {
                    return $encoded;
                }
            }
        }

        return $this->text($value, $context);
    }

    private function text(string $text, RedactionContext $context): string
    {
        foreach ($this->redactors as $redactor) {
            $text = $redactor->redact($text, $context);
        }

        return $text;
    }

    private function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);

        foreach ($this->sensitiveKeys as $word) {
            if (str_contains($key, $word)) {
                return true;
            }
        }

        return false;
    }
}
