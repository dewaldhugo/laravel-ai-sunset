<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Enums\RetirementStatus;
use DewaldHugo\Sunset\Usage\BufferedUsageWriter;
use DewaldHugo\Sunset\Usage\UsageEntry;
use DewaldHugo\Sunset\Usage\UsageReport;
use DewaldHugo\Sunset\Usage\UsageReporter;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Shows the models the app really used in the last N days, with retirement data.
 *
 * This is the authoritative exposure view. `sunset:scan` is the fast view for CI.
 * Exit codes: 0 normally, 1 when a used model is retired or retires within the
 * --fail-within window, 2 when the command could not run.
 */
class UsageCommand extends Command
{
    protected $signature = 'sunset:usage
        {--days=30 : How many days to look back, counting today}
        {--json : Print the result as JSON and nothing else}
        {--by-agent : Show each agent class on its own row}
        {--fail-within= : Exit with code 1 if a used model is retired or retires within this many days}';

    protected $description = 'Show the AI models the app really used recently, and when each one retires';

    public function handle(): int
    {
        $days = $this->wholeNumber('days', 1);
        $failWithin = $this->option('fail-within') === null ? null : $this->wholeNumber('fail-within', 0);

        if ($days === false || $failWithin === false) {
            $this->components->error('The --days option must be a whole number of 1 or more, and --fail-within a whole number of 0 or more.');

            return 2;
        }

        $table = $this->laravel->make(UsageTable::class);

        try {
            $ready = $table->exists();
        } catch (Throwable $throwable) {
            $this->components->error('The usage table could not be checked. '.$throwable->getMessage());

            return 2;
        }

        if (! $ready) {
            $this->components->error('The "'.UsageTable::NAME.'" table does not exist.');
            $this->line('Run these two commands, then use your app for a while:');
            $this->line('  php artisan vendor:publish --tag=sunset-migrations');
            $this->line('  php artisan migrate');

            return 2;
        }

        $this->flushBuffer();

        $report = $this->laravel->make(UsageReporter::class)->report(
            $days,
            (bool) $this->option('by-agent'),
            Carbon::now(),
            max(0, (int) config('sunset.scan.warn_within_days', 30)),
        );

        $exceeded = $failWithin === null ? [] : $report->retiringWithin($failWithin);

        if ($this->option('json')) {
            $data = $report->toArray();

            if ($failWithin !== null) {
                $data['fail_within'] = ['days' => $failWithin, 'exceeded' => $exceeded !== [], 'count' => count($exceeded)];
            }

            $this->output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $exceeded === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->printReport($report, (bool) $this->option('by-agent'));

        if ($exceeded !== []) {
            $this->newLine();
            $this->components->error(count($exceeded).' model(s) in use are retired or retire within '.$failWithin.' days.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * In buffered mode, write the pending counts to the database first, so the report includes them.
     */
    private function flushBuffer(): void
    {
        if (config('sunset.usage.mode') !== 'buffered') {
            return;
        }

        try {
            $this->laravel->make(BufferedUsageWriter::class)->flush();
        } catch (Throwable $throwable) {
            $this->components->warn('The buffered counts could not be written, so the report may be missing recent requests. '.$throwable->getMessage());
        }
    }

    private function printReport(UsageReport $report, bool $byAgent): void
    {
        if ($report->entries === []) {
            $this->components->info('No model usage was recorded in the last '.$report->days.' day(s).');
            $this->line('If your app made AI calls in that time, check that tracking is on (sunset.usage.enabled) and that queue workers and the web app use the same database.');

            return;
        }

        $this->table(
            ['Status', 'Provider', 'Model', 'Requests', 'Failures', 'Not found', $byAgent ? 'Agent' : 'Agents', 'Last seen', 'Retires', 'Days left', 'Replacement', 'Catalog'],
            array_map(fn (UsageEntry $entry): array => $this->row($entry, $byAgent), $report->entries),
        );

        $this->newLine();
        $this->line(sprintf(
            'Last %d day(s), from %s (UTC): %d model(s), %d completed request(s), %d failed attempt(s).',
            $report->days,
            $report->from,
            count($report->entries),
            $report->totalRequests(),
            $report->totalFailures(),
        ));

        foreach ($report->withNotFoundErrors() as $entry) {
            $this->line('  '.OutputFormatter::escape(sprintf(
                'Warning: %s / %s returned %d "model not found" error(s). The model may be retired or misspelled.',
                $entry->row->provider,
                $entry->row->model,
                $entry->row->notFoundFailures,
            )));
        }

        $unknown = array_filter($report->entries, static fn (UsageEntry $entry): bool => $entry->status === RetirementStatus::Unknown);

        if ($unknown !== []) {
            $this->line('  '.count($unknown).' model(s) are unknown: not in the catalog, or the id matches more than one catalog entry. Add them to catalog.overrides if you know their dates.');
        }

        $this->line('Only models that were called in this window are listed. Models that appear in your code but were not called are shown by: php artisan sunset:scan');
    }

    /**
     * @return list<string>
     */
    private function row(UsageEntry $entry, bool $byAgent): array
    {
        $row = $entry->row;

        $status = match ($entry->status) {
            RetirementStatus::Retired => '<fg=red>retired</>',
            RetirementStatus::Retiring => '<fg=yellow>retiring</>',
            RetirementStatus::Ok => '<fg=green>ok</>',
            RetirementStatus::Unknown => '<fg=gray>unknown</>',
        };

        $catalog = match (true) {
            $entry->record !== null => $entry->record->source,
            $entry->unknownReason === 'ambiguous' => 'ambiguous',
            default => 'not in catalog',
        };

        return [
            $status,
            OutputFormatter::escape($row->provider),
            OutputFormatter::escape($row->model.($row->resolvedModel === null ? '' : ' -> '.$row->resolvedModel)),
            number_format($row->requests),
            number_format($row->failures),
            number_format($row->notFoundFailures),
            OutputFormatter::escape($byAgent ? (string) ($row->agent ?? '-') : (string) $row->agents),
            $row->lastSeen,
            $entry->record?->deprecationDate?->format('Y-m-d') ?? '-',
            $entry->daysRemaining === null ? '-' : (string) $entry->daysRemaining,
            OutputFormatter::escape($entry->record->suggestedReplacement ?? '-'),
            $catalog,
        ];
    }

    /**
     * @return int|false The number, or false when the option is not a whole number of at least the minimum.
     */
    private function wholeNumber(string $option, int $minimum): int|false
    {
        $value = $this->option($option);

        return is_string($value) && ctype_digit($value) && (int) $value >= $minimum ? (int) $value : false;
    }
}
