<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use InvalidArgumentException;

/**
 * Records that the app declares in `config/sunset.php` under `catalog.overrides`.
 *
 * Use it for private or fine-tuned models, negotiated prices, and your own
 * internal retirement dates. A record here replaces the whole record from any
 * later source. It does not merge with it.
 */
final class ConfigOverrideCatalog implements CatalogSource
{
    /** The catalog source name shown in reports. */
    public const SOURCE = 'config';

    private readonly ModelIndex $index;

    /**
     * @param  array<array-key, mixed>  $overrides  The `catalog.overrides` config value.
     *
     * @throws CatalogException When an override is malformed.
     */
    public function __construct(ModelIdNormalizer $normalizer, array $overrides)
    {
        $records = [];

        foreach ($overrides as $position => $override) {
            $records[] = $this->record($position, $override);
        }

        $this->index = new ModelIndex($normalizer, $records);
    }

    public function name(): string
    {
        return self::SOURCE;
    }

    public function resolve(string $provider, string $modelId): ModelResolution
    {
        return $this->index->resolve($provider, $modelId);
    }

    private function record(int|string $position, mixed $override): ModelRecord
    {
        $where = "sunset.catalog.overrides[{$position}]";

        if (! is_array($override)) {
            throw new CatalogException("{$where} must be an array.");
        }

        $provider = $override['provider'] ?? null;
        $model = $override['model'] ?? null;

        if (! is_string($provider) || $provider === '' || ! is_string($model) || $model === '') {
            throw new CatalogException("{$where} needs a non-empty \"provider\" and \"model\".");
        }

        $date = null;

        if (($override['retires_on'] ?? null) !== null) {
            try {
                $date = ModelRecord::parseDate(is_string($override['retires_on']) ? $override['retires_on'] : '');
            } catch (InvalidArgumentException $exception) {
                throw new CatalogException("{$where}.retires_on: ".$exception->getMessage(), 0, $exception);
            }
        }

        return new ModelRecord(
            provider: (new ProviderMap)->canonical($provider),
            modelId: $model,
            aliases: $this->aliases($where, $override['aliases'] ?? []),
            deprecationDate: $date,
            suggestedReplacement: $this->optionalString($where, 'replacement', $override['replacement'] ?? null),
            inputPerMillion: $this->optionalPrice($where, 'input_per_million', $override['input_per_million'] ?? null),
            outputPerMillion: $this->optionalPrice($where, 'output_per_million', $override['output_per_million'] ?? null),
            cachedInputPerMillion: $this->optionalPrice($where, 'cached_input_per_million', $override['cached_input_per_million'] ?? null),
            sourceUrl: $this->optionalString($where, 'url', $override['url'] ?? null),
            source: self::SOURCE,
        );
    }

    /**
     * @return list<string>
     */
    private function aliases(string $where, mixed $aliases): array
    {
        if (! is_array($aliases) || array_filter($aliases, 'is_string') !== $aliases) {
            throw new CatalogException("{$where}.aliases must be a list of strings.");
        }

        return array_values($aliases);
    }

    private function optionalString(string $where, string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new CatalogException("{$where}.{$field} must be a string or null.");
        }

        return $value;
    }

    private function optionalPrice(string $where, string $field, mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) && ! is_float($value) || $value < 0) {
            throw new CatalogException("{$where}.{$field} must be a number that is zero or more, or null.");
        }

        return (float) $value;
    }
}
