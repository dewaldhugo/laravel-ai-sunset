<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

/**
 * One provider and model that an agent or a call can end up using.
 *
 * An agent with a failover list has one pick for each provider in the list.
 */
final readonly class Pick
{
    /**
     * @param  string|null  $provider  The provider name, or null when it could not be read.
     * @param  string|null  $model  The model id, or null when it could not be read.
     * @param  string|null  $reason  Why the provider or model could not be read.
     * @param  'method'|'attribute'|'argument'|'default'  $source  Where the model was declared.
     * @param  string|null  $file  The file that declares it, when it differs from the agent's own file (an inherited method).
     * @param  string|null  $note  A plain-English remark for reports, for example "cheapest model of provider anthropic".
     */
    public function __construct(
        public ?string $provider,
        public ?string $model,
        public ?string $reason,
        public string $source,
        public int $line,
        public ?string $file = null,
        public ?string $note = null,
    ) {}
}
