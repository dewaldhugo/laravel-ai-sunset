<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Contracts;

use DewaldHugo\Sunset\Redaction\RedactionContext;

/**
 * Finds one kind of sensitive value in text and replaces it with a placeholder.
 *
 * Redactors run, in the order of `capture.redactors`, on every piece of text in a
 * capture before anything is saved. To add your own, implement this interface and list
 * the class in the config. See `docs/redaction.md`.
 *
 * A redactor must be deterministic. Ask the context for the placeholder, and the same
 * value gets the same placeholder (`[EMAIL_1]`) everywhere in one capture. It must also
 * be safe to run on text that is already redacted.
 */
interface Redactor
{
    /**
     * A short name, for example "email".
     */
    public function name(): string;

    /**
     * Return the text with every sensitive value of this kind replaced.
     */
    public function redact(string $text, RedactionContext $context): string;
}
