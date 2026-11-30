<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Redaction;

/**
 * Remembers the placeholders handed out while one capture is redacted.
 *
 * The same value always gets the same placeholder inside one capture, so a reader can
 * still see that two messages talk about the same email address. A new capture starts
 * with a new context, so placeholders say nothing across captures.
 */
final class RedactionContext
{
    /** @var array<string, string> */
    private array $placeholders = [];

    /** @var array<string, int> */
    private array $counters = [];

    private int $replacements = 0;

    /**
     * The placeholder for a value, for example `[EMAIL_1]`.
     *
     * @param  string  $label  The kind of value, in capitals, for example "EMAIL".
     * @param  string  $identity  The value in a normal form, so that `A@x.com` and `a@x.com` are one value.
     */
    public function placeholder(string $label, string $identity): string
    {
        $key = $label."\0".$identity;

        if (! isset($this->placeholders[$key])) {
            $this->counters[$label] = ($this->counters[$label] ?? 0) + 1;
            $this->placeholders[$key] = '['.$label.'_'.$this->counters[$label].']';
        }

        $this->replacements++;

        return $this->placeholders[$key];
    }

    /**
     * Count a replacement that was not made with a placeholder, for example a scrubbed key.
     */
    public function noteReplacement(): void
    {
        $this->replacements++;
    }

    /**
     * How many values were replaced so far.
     */
    public function replacements(): int
    {
        return $this->replacements;
    }
}
