<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

/**
 * Splits a model id into parts so it can be matched to a catalog record.
 *
 * Real model ids are messy. The same model can be written as `claude-haiku-4-5`,
 * `claude-haiku-4-5-20251001`, `anthropic/claude-haiku-4-5` or, on Bedrock,
 * `us.anthropic.claude-haiku-4-5-20251001-v1:0`. This class only describes the id.
 * The matching rules live in {@see ModelIndex}.
 *
 * Known limit: dates written without a year (`gpt-4-0613`) or as a short year and
 * month (`mistral-large-2411`) are not treated as dates. They stay part of the id,
 * which means they match only exactly.
 */
final class ModelIdNormalizer
{
    /**
     * A date snapshot at the end of an id: `-2024-08-06`, `-20241022`, or `@20250101`.
     * It may be followed by a Bedrock version suffix such as `-v2:0`.
     */
    private const DATE_PATTERN = '/(?<sep>[-@])(?<year>20\d{2})-?(?<month>\d{2})-?(?<day>\d{2})(?=$|-v\d+(?::\d+)?$)/';

    public function __construct(private readonly ProviderMap $providers = new ProviderMap) {}

    /**
     * Describe a model id.
     */
    public function normalize(string $provider, string $model): NormalizedModelId
    {
        $provider = $this->providers->canonical($provider);
        $id = strtolower(trim($this->stripProviderPrefix($provider, $model)));

        [$base, $date] = $this->splitDate($id);

        return new NormalizedModelId(
            provider: $provider,
            original: $model,
            id: $id,
            base: $base,
            date: $date,
            isLatest: str_ends_with($id, '-latest') || str_ends_with($id, ':latest'),
            regionless: $this->stripRegion($provider, $id),
        );
    }

    /**
     * Remove a leading provider prefix such as `gemini/`, `azure/` or `models/`.
     * The case of the rest of the id is kept. Only one prefix is removed.
     */
    public function stripProviderPrefix(string $provider, string $model): string
    {
        $model = trim($model);
        $prefixes = $this->providers->keyPrefixes($provider);

        if ($this->providers->canonical($provider) === 'gemini') {
            $prefixes[] = 'models';
        }

        foreach ($prefixes as $prefix) {
            $needle = $prefix.'/';

            if (stripos($model, $needle) === 0) {
                return substr($model, strlen($needle));
            }
        }

        return $model;
    }

    /**
     * @return array{0: string, 1: string|null} The id without the date, and the date as `YYYY-MM-DD`.
     */
    private function splitDate(string $id): array
    {
        if (preg_match(self::DATE_PATTERN, $id, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [$id, null];
        }

        $year = (int) $match['year'][0];
        $month = (int) $match['month'][0];
        $day = (int) $match['day'][0];

        if (! checkdate($month, $day, $year)) {
            return [$id, null];
        }

        $start = $match[0][1];
        $base = substr($id, 0, $start).substr($id, $start + strlen($match[0][0]));

        return [$base, sprintf('%04d-%02d-%02d', $year, $month, $day)];
    }

    private function stripRegion(string $provider, string $id): ?string
    {
        foreach ($this->providers->regionPrefixes($provider) as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return substr($id, strlen($prefix));
            }
        }

        return null;
    }
}
