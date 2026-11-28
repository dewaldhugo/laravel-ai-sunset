<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;

/**
 * Resolves a model through an ordered list of catalog sources.
 *
 * The default chain is `config`, then `litellm`. A hosted catalog would be one
 * more source placed first. See `docs/extending.md`.
 *
 * - The first source that finds the model wins.
 * - A source that does not know the model passes it to the next source.
 * - A source that reports the model as ambiguous ends the search. A later
 *   source must not quietly pick an answer the earlier source refused to give.
 */
final class ChainCatalog implements CatalogSource
{
    /**
     * @param  list<CatalogSource>  $sources
     */
    public function __construct(private readonly array $sources) {}

    public function name(): string
    {
        return 'chain';
    }

    public function resolve(string $provider, string $modelId): ModelResolution
    {
        foreach ($this->sources as $source) {
            $resolution = $source->resolve($provider, $modelId);

            if ($resolution->outcome !== ResolutionOutcome::NotFound) {
                return $resolution;
            }
        }

        return ModelResolution::notFound();
    }

    /**
     * The sources in this chain, in order.
     *
     * @return list<CatalogSource>
     */
    public function sources(): array
    {
        return $this->sources;
    }
}
