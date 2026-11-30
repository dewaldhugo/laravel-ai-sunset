<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Capture\CapturedRequest;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\Support\ProbedTable;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Deletes old captures, old skip counts and old usage rows.
 *
 * Captures and skip counts are kept for `capture.retention_days` (default 14). Usage rows are kept for
 * `usage.retention_days` (default 400). Rows are deleted in batches of 1000, so a big clean-up does not lock a table.
 *
 * It is not scheduled for you. Add it to your scheduler, for example:
 * `Schedule::command('sunset:prune')->daily();`
 */
class PruneCommand extends Command
{
    private const BATCH = 1000;

    protected $signature = 'sunset:prune {--dry-run : Only count what would be deleted}';

    protected $description = 'Delete captures and usage rows that are older than their retention period';

    public function handle(): int
    {
        $captureDays = $this->days('sunset.capture.retention_days', 14);
        $usageDays = $this->days('sunset.usage.retention_days', 400);

        if ($captureDays === null || $usageDays === null) {
            $this->components->error('capture.retention_days and usage.retention_days must be whole numbers of 1 or more.');

            return 2;
        }

        $dry = (bool) $this->option('dry-run');
        $captureCutoff = Carbon::now()->subDays($captureDays);
        $skipCutoff = Carbon::now('UTC')->subDays($captureDays)->format('Y-m-d');
        $usageCutoff = Carbon::now('UTC')->subDays($usageDays)->format('Y-m-d');

        $rows = [
            ['Captures', "older than {$captureDays} days", $this->prune($this->laravel->make(CaptureTable::class), CapturedRequest::TABLE, 'captured_at', $captureCutoff->format('Y-m-d H:i:s'), $dry)],
            ['Capture skip counts', "older than {$captureDays} days", $this->prune($this->laravel->make(SkipTable::class), SkipTable::NAME, 'day', $skipCutoff, $dry)],
            ['Usage rows', "older than {$usageDays} days", $this->prune($this->laravel->make(UsageTable::class), UsageTable::NAME, 'day', $usageCutoff, $dry)],
        ];

        $this->table(['What', 'Age', $dry ? 'Would delete' : 'Deleted'], array_map(
            static fn (array $row): array => [$row[0], $row[1], $row[2] ?? 'table not found'],
            $rows,
        ));

        if ($dry) {
            $this->components->info('Dry run. Nothing was deleted.');
        }

        return self::SUCCESS;
    }

    /**
     * Delete the rows older than the cutoff, and return how many. Null means the table does not exist.
     */
    private function prune(ProbedTable $probe, string $table, string $column, string $cutoff, bool $dry): ?int
    {
        if (! $probe->exists()) {
            return null;
        }

        $connection = $probe->connection();

        if ($dry) {
            return $connection->table($table)->where($column, '<', $cutoff)->count();
        }

        $deleted = 0;

        do {
            $ids = $connection->table($table)->where($column, '<', $cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

            if ($ids !== []) {
                $deleted += $connection->table($table)->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::BATCH);

        return $deleted;
    }

    private function days(string $key, int $default): ?int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : null;
    }
}
