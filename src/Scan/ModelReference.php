<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use DewaldHugo\Sunset\Enums\ReferenceKind;

/**
 * One place in the project that names a provider and model, or should.
 *
 * When the model cannot be read from the code, `$reason` says why and `$model` is null.
 */
final readonly class ModelReference
{
    /**
     * @param  string  $file  The path relative to the project root, with forward slashes.
     * @param  int|null  $line  The line number, or null when the file could not be read for line numbers.
     * @param  string|null  $provider  The provider name as the SDK uses it, for example "anthropic".
     * @param  'certain'|'probable'  $confidence  "probable" means the code looks like an SDK call but the receiver was not proven to be an agent.
     * @param  string|null  $agent  The agent class, when the reference belongs to one.
     * @param  string|null  $reason  Why the provider or model could not be read.
     * @param  string|null  $note  A plain-English remark, for example "cheapest model of provider anthropic".
     */
    public function __construct(
        public string $file,
        public ?int $line,
        public ReferenceKind $kind,
        public ?string $provider,
        public ?string $model,
        public string $confidence = 'certain',
        public ?string $agent = null,
        public ?string $reason = null,
        public ?string $note = null,
    ) {}

    /**
     * The location as `path:line`.
     */
    public function location(): string
    {
        return $this->line === null ? $this->file : $this->file.':'.$this->line;
    }

    /**
     * True when the provider and model are both known.
     */
    public function isReadable(): bool
    {
        return $this->reason === null && $this->provider !== null && $this->model !== null;
    }
}
