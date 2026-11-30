<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use Carbon\CarbonInterface;
use DewaldHugo\Sunset\Enums\RetirementStatus;

/**
 * The result of a scan: every finding, plus an honest account of what the scan could not see.
 */
final readonly class ScanReport
{
    /**
     * @param  list<Finding>  $findings  Sorted with the most urgent first.
     * @param  list<string>  $warnings  Files that could not be read, and similar problems.
     * @param  int  $filesScanned  How many PHP files were read.
     * @param  int  $nonTextCalls  Calls to embeddings, images, audio and other non-text SDK features. They are not checked.
     * @param  list<string>  $catalogSources  The names of the catalog sources that were asked, in order.
     * @param  list<string>  $paths  The folders that were searched.
     */
    public function __construct(
        public array $findings,
        public array $warnings,
        public int $filesScanned,
        public int $nonTextCalls,
        public array $catalogSources,
        public array $paths,
        public CarbonInterface $generatedAt,
    ) {}

    /**
     * How many findings have the given status.
     */
    public function count(RetirementStatus $status): int
    {
        return count(array_filter($this->findings, static fn (Finding $finding): bool => $finding->status === $status));
    }

    /**
     * Findings to show. Unknown ones are shown only on request.
     *
     * @return list<Finding>
     */
    public function visible(bool $includeUnknown): array
    {
        return array_values(array_filter(
            $this->findings,
            static fn (Finding $finding): bool => $includeUnknown || $finding->status !== RetirementStatus::Unknown,
        ));
    }

    /**
     * How many references use a model that cannot be read from the code.
     */
    public function dynamicCount(): int
    {
        return count(array_filter($this->findings, static fn (Finding $finding): bool => $finding->unknownReason === 'dynamic'));
    }

    /**
     * Findings that are retired or retire within the given number of days.
     *
     * @return list<Finding>
     */
    public function retiringWithin(int $days): array
    {
        return array_values(array_filter(
            $this->findings,
            static fn (Finding $finding): bool => $finding->daysRemaining !== null && $finding->daysRemaining <= $days,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeUnknown): array
    {
        return [
            'generated_at' => $this->generatedAt->toIso8601String(),
            'summary' => [
                'total' => count($this->findings),
                'retired' => $this->count(RetirementStatus::Retired),
                'retiring' => $this->count(RetirementStatus::Retiring),
                'ok' => $this->count(RetirementStatus::Ok),
                'unknown' => $this->count(RetirementStatus::Unknown),
            ],
            'findings' => array_map(static fn (Finding $finding): array => $finding->toArray(), $this->visible($includeUnknown)),
            'blind_spots' => [
                'dynamic_references' => $this->dynamicCount(),
                'non_text_calls' => $this->nonTextCalls,
                'files_with_parse_errors' => count(array_filter($this->warnings, static fn (string $warning): bool => str_contains($warning, 'could not be parsed'))),
                'note' => 'A static scan cannot see model names that are built at runtime, read from a database, or passed through variables.',
            ],
            'scan' => [
                'files_scanned' => $this->filesScanned,
                'paths' => $this->paths,
                'catalog_sources' => $this->catalogSources,
            ],
            'warnings' => $this->warnings,
        ];
    }
}
