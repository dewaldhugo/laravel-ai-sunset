<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DewaldHugo\Sunset\Enums\RetirementStatus;
use InvalidArgumentException;
use Throwable;

/**
 * What the catalog knows about one model.
 *
 * Prices are in US dollars per one million tokens. A null value means the
 * catalog does not know. Retirement dates are calendar dates in UTC.
 */
final readonly class ModelRecord
{
    /**
     * @param  list<string>  $aliases  Other ids that point to this model.
     * @param  string  $source  The name of the catalog source that supplied this record.
     */
    public function __construct(
        public string $provider,
        public string $modelId,
        public array $aliases = [],
        public ?CarbonImmutable $deprecationDate = null,
        public ?string $suggestedReplacement = null,
        public ?float $inputPerMillion = null,
        public ?float $outputPerMillion = null,
        public ?float $cachedInputPerMillion = null,
        public ?string $sourceUrl = null,
        public string $source = 'unknown',
    ) {}

    /**
     * Parse a `YYYY-MM-DD` string into a UTC calendar date.
     *
     * @throws InvalidArgumentException When the value is not a real date in that format.
     */
    public static function parseDate(string $value): CarbonImmutable
    {
        $value = trim($value);

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        } catch (Throwable) {
            $date = null;
        }

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("[{$value}] is not a valid date. Use the format YYYY-MM-DD.");
        }

        return $date;
    }

    /**
     * Whole days from today (in UTC) until the retirement date.
     * Zero means it retires today. A negative number means it is already gone.
     * Null means there is no known retirement date.
     */
    public function daysRemaining(CarbonInterface $now): ?int
    {
        if ($this->deprecationDate === null) {
            return null;
        }

        $today = self::parseDate($now->copy()->utc()->format('Y-m-d'));

        return (int) round($today->diffInDays($this->deprecationDate, false));
    }

    /**
     * The retirement status of this model.
     *
     * A model with no known date is "ok". "Unknown" is for models that are not in the catalog at all.
     *
     * @param  int  $withinDays  The size of the warning window, in days.
     */
    public function status(CarbonInterface $now, int $withinDays): RetirementStatus
    {
        $days = $this->daysRemaining($now);

        return match (true) {
            $days === null => RetirementStatus::Ok,
            $days <= 0 => RetirementStatus::Retired,
            $days <= $withinDays => RetirementStatus::Retiring,
            default => RetirementStatus::Ok,
        };
    }

    /**
     * A string that is equal for two records that carry the same facts.
     * It is used to tell a real ambiguity from a harmless duplicate.
     */
    public function signature(): string
    {
        return implode('|', [
            $this->deprecationDate?->format('Y-m-d') ?? '-',
            $this->suggestedReplacement ?? '-',
            $this->inputPerMillion ?? '-',
            $this->outputPerMillion ?? '-',
            $this->cachedInputPerMillion ?? '-',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->modelId,
            'aliases' => $this->aliases,
            'retires_on' => $this->deprecationDate?->format('Y-m-d'),
            'replacement' => $this->suggestedReplacement,
            'input_per_million' => $this->inputPerMillion,
            'output_per_million' => $this->outputPerMillion,
            'cached_input_per_million' => $this->cachedInputPerMillion,
            'url' => $this->sourceUrl,
            'source' => $this->source,
        ];
    }
}
