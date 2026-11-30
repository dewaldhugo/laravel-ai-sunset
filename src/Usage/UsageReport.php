<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Carbon\CarbonInterface;
use DewaldHugo\Sunset\Enums\RetirementStatus;

/**
 * The models an app actually used in a time window, with retirement data.
 */
final readonly class UsageReport
{
    /**
     * @param  list<UsageEntry>  $entries  Most urgent first.
     * @param  int  $days  The size of the window.
     * @param  string  $from  The first day of the window, `YYYY-MM-DD` (UTC).
     */
    public function __construct(
        public array $entries,
        public int $days,
        public string $from,
        public CarbonInterface $generatedAt,
    ) {}

    /**
     * How many entries have the given status.
     */
    public function count(RetirementStatus $status): int
    {
        return count(array_filter($this->entries, static fn (UsageEntry $entry): bool => $entry->status === $status));
    }

    public function totalRequests(): int
    {
        return array_sum(array_map(static fn (UsageEntry $entry): int => $entry->row->requests, $this->entries));
    }

    public function totalFailures(): int
    {
        return array_sum(array_map(static fn (UsageEntry $entry): int => $entry->row->failures, $this->entries));
    }

    /**
     * Entries whose model is retired or retires within the given number of days.
     *
     * @return list<UsageEntry>
     */
    public function retiringWithin(int $days): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (UsageEntry $entry): bool => $entry->daysRemaining !== null && $entry->daysRemaining <= $days,
        ));
    }

    /**
     * Entries whose model returned a "model not found" error.
     *
     * @return list<UsageEntry>
     */
    public function withNotFoundErrors(): array
    {
        return array_values(array_filter($this->entries, static fn (UsageEntry $entry): bool => $entry->row->notFoundFailures > 0));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'generated_at' => $this->generatedAt->toIso8601String(),
            'window' => ['days' => $this->days, 'from' => $this->from, 'to' => $this->generatedAt->copy()->utc()->format('Y-m-d')],
            'summary' => [
                'models' => count($this->entries),
                'requests' => $this->totalRequests(),
                'failures' => $this->totalFailures(),
                'retired' => $this->count(RetirementStatus::Retired),
                'retiring' => $this->count(RetirementStatus::Retiring),
                'ok' => $this->count(RetirementStatus::Ok),
                'unknown' => $this->count(RetirementStatus::Unknown),
            ],
            'models' => array_map(static fn (UsageEntry $entry): array => $entry->toArray(), $this->entries),
        ];
    }
}
