<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use Carbon\CarbonImmutable;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use InvalidArgumentException;

/**
 * Turns LiteLLM's `model_prices_and_context_window.json` into catalog records.
 *
 * The raw file is large (several megabytes) and covers images, audio and
 * embeddings. {@see self::trim()} keeps only the text models and only the
 * fields Sunset uses. Both the cache and the bundled snapshot store the
 * trimmed form.
 */
final class LiteLlmMapper
{
    /** The catalog source name shown in reports. */
    public const SOURCE = 'litellm';

    /** Where the data comes from. Used as the source URL of every record. */
    public const SOURCE_URL = 'https://github.com/BerriAI/litellm/blob/main/model_prices_and_context_window.json';

    /**
     * LiteLLM `mode` values that describe text generation.
     *
     * @var list<string>
     */
    private const TEXT_MODES = ['chat', 'completion', 'responses'];

    /**
     * The fields kept from each LiteLLM entry.
     *
     * @var list<string>
     */
    private const KEPT_FIELDS = [
        'litellm_provider',
        'mode',
        'input_cost_per_token',
        'output_cost_per_token',
        'cache_read_input_token_cost',
        'deprecation_date',
    ];

    public function __construct(private readonly ModelIdNormalizer $normalizer = new ModelIdNormalizer, private readonly ProviderMap $providers = new ProviderMap) {}

    /**
     * Keep only text models and only the fields Sunset uses. The result is sorted by key.
     *
     * @param  array<array-key, mixed>  $raw  The decoded LiteLLM file.
     * @return array<string, array<string, mixed>>
     */
    public function trim(array $raw): array
    {
        $trimmed = [];

        foreach ($raw as $key => $entry) {
            if (! is_string($key) || $key === 'sample_spec' || ! is_array($entry)) {
                continue;
            }

            if (! is_string($entry['litellm_provider'] ?? null) || ! in_array($entry['mode'] ?? null, self::TEXT_MODES, true)) {
                continue;
            }

            $trimmed[$key] = array_intersect_key($entry, array_flip(self::KEPT_FIELDS));
        }

        ksort($trimmed);

        return $trimmed;
    }

    /**
     * Build the lookup index from trimmed data.
     *
     * @param  array<string, array<string, mixed>>  $trimmed
     */
    public function index(array $trimmed): ModelIndex
    {
        return new ModelIndex($this->normalizer, $this->records($trimmed));
    }

    /**
     * Turn trimmed entries into records. Prices become dollars per million tokens.
     *
     * @param  array<string, array<string, mixed>>  $trimmed
     * @return list<ModelRecord>
     */
    public function records(array $trimmed): array
    {
        $records = [];

        foreach ($trimmed as $key => $entry) {
            $litellmProvider = $entry['litellm_provider'] ?? null;

            if (! is_string($litellmProvider)) {
                continue;
            }

            $provider = $this->providers->canonical($litellmProvider);

            $records[] = new ModelRecord(
                provider: $provider,
                modelId: $this->modelId($provider, $litellmProvider, $key),
                deprecationDate: $this->date($entry['deprecation_date'] ?? null),
                inputPerMillion: $this->perMillion($entry['input_cost_per_token'] ?? null),
                outputPerMillion: $this->perMillion($entry['output_cost_per_token'] ?? null),
                cachedInputPerMillion: $this->perMillion($entry['cache_read_input_token_cost'] ?? null),
                sourceUrl: self::SOURCE_URL,
                source: self::SOURCE,
            );
        }

        return $records;
    }

    /**
     * Write trimmed data as a snapshot file body: one model per line, so diffs stay readable.
     *
     * @param  array<string, array<string, mixed>>  $trimmed
     * @param  array<string, mixed>  $meta  Facts about the snapshot, for example when it was made.
     */
    public function encodeSnapshot(array $trimmed, array $meta): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

        $lines = [];

        foreach ($trimmed as $key => $entry) {
            $lines[] = '    '.json_encode((string) $key, $flags).': '.json_encode($entry, $flags);
        }

        return "{\n  \"_meta\": ".json_encode($meta, $flags).",\n  \"models\": {\n".implode(",\n", $lines)."\n  }\n}\n";
    }

    /**
     * Read the `models` map from the body of a snapshot file.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws CatalogException When the body is not a valid snapshot.
     */
    public function decodeSnapshot(string $body): array
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded) || ! is_array($decoded['models'] ?? null)) {
            throw new CatalogException('The catalog snapshot is not valid. Expected a JSON object with a "models" key.');
        }

        /** @var array<string, array<string, mixed>> $models */
        $models = $decoded['models'];

        return $models;
    }

    private function modelId(string $provider, string $litellmProvider, string $key): string
    {
        $id = $this->normalizer->stripProviderPrefix($provider, $key);

        if ($id === $key && str_starts_with($key, $litellmProvider.'/')) {
            return substr($key, strlen($litellmProvider) + 1);
        }

        return $id;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return ModelRecord::parseDate($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function perMillion(mixed $perToken): ?float
    {
        if (! is_int($perToken) && ! is_float($perToken)) {
            return null;
        }

        return round($perToken * 1_000_000, 6);
    }
}
