<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Carbon\CarbonInterface;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Enums\ResolutionOutcome;
use DewaldHugo\Sunset\Enums\RetirementStatus;
use DewaldHugo\Sunset\Scan\ProviderDefaults;

/**
 * Builds the "models actually used" report: usage from the database, joined to the catalog.
 *
 * The catalog is asked about the model the provider reported (`resolved_model`) first,
 * because it is exact. An alias such as `gpt-4o` can match several dated snapshots with
 * different retirement dates, and then it is unknown. The requested model is the fallback.
 */
class UsageReporter
{
    public function __construct(
        private readonly UsageRepository $repository,
        private readonly CatalogSource $catalog,
        private readonly ProviderDefaults $defaults,
    ) {}

    public function report(int $days, bool $byAgent, CarbonInterface $now, int $warnWithinDays): UsageReport
    {
        $today = $now->copy()->utc()->startOfDay();
        $from = $today->copy()->subDays(max(1, $days) - 1)->format('Y-m-d');

        $entries = array_map(
            fn (UsageRow $row): UsageEntry => $this->entry($row, $now, $warnWithinDays),
            $this->repository->rows($from, $byAgent),
        );

        usort($entries, static function (UsageEntry $a, UsageEntry $b): int {
            $rank = static fn (UsageEntry $entry): int => match ($entry->status) {
                RetirementStatus::Retired => 0,
                RetirementStatus::Retiring => 1,
                RetirementStatus::Ok => 2,
                RetirementStatus::Unknown => 3,
            };

            return [$rank($a), $a->daysRemaining ?? PHP_INT_MAX, -$a->row->requests] <=> [$rank($b), $b->daysRemaining ?? PHP_INT_MAX, -$b->row->requests];
        });

        return new UsageReport($entries, max(1, $days), $from, $now);
    }

    private function entry(UsageRow $row, CarbonInterface $now, int $warnWithinDays): UsageEntry
    {
        $driver = $this->defaults->driverFor($row->provider);
        $ambiguous = [];

        foreach (array_filter([['resolved', $row->resolvedModel], ['requested', $row->model]], static fn (array $pair): bool => $pair[1] !== null) as [$matchedOn, $model]) {
            $resolution = $this->catalog->resolve($driver, (string) $model);

            if ($resolution->outcome === ResolutionOutcome::Found && $resolution->record !== null) {
                return new UsageEntry(
                    $row,
                    $resolution->record->status($now, $warnWithinDays),
                    $resolution->record,
                    $resolution->record->daysRemaining($now),
                    $driver,
                    $matchedOn,
                );
            }

            if ($resolution->outcome === ResolutionOutcome::Ambiguous) {
                $ambiguous = [...$ambiguous, ...$resolution->candidates];
            }
        }

        return new UsageEntry(
            $row,
            RetirementStatus::Unknown,
            null,
            null,
            $driver,
            null,
            $ambiguous === [] ? 'not_in_catalog' : 'ambiguous',
            array_values(array_unique($ambiguous)),
        );
    }
}
