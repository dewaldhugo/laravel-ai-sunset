<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Contracts;

use DewaldHugo\Sunset\Catalog\ModelResolution;

/**
 * A source of model retirement and pricing data.
 *
 * The package resolves models through an ordered chain of sources (see
 * `config/sunset.php`, key `catalog.chain`). To add your own source, implement
 * this interface and list its class name in the chain. The first source that
 * returns a `Found` resolution wins. A source that is not sure must return
 * `NotFound` or `Ambiguous`. It must never guess.
 */
interface CatalogSource
{
    /**
     * A short, stable name for this source, for example "config" or "litellm".
     * It is shown in reports as the catalog source.
     */
    public function name(): string;

    /**
     * Resolve a model.
     *
     * @param  string  $provider  The laravel/ai provider name, for example "anthropic".
     * @param  string  $modelId  The model id exactly as it appears in code or config.
     */
    public function resolve(string $provider, string $modelId): ModelResolution;
}
