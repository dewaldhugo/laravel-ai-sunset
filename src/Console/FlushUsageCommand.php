<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Usage\BufferedUsageWriter;
use DewaldHugo\Sunset\Usage\UsageTable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Writes the counts buffered in the cache to the database. Schedule it every minute in buffered mode.
 */
class FlushUsageCommand extends Command
{
    protected $signature = 'sunset:usage:flush';

    protected $description = 'Write buffered model usage counts from the cache to the database';

    public function handle(): int
    {
        if (config('sunset.usage.mode') !== 'buffered') {
            $this->components->info('Nothing to flush. Usage tracking is in "direct" mode (sunset.usage.mode).');

            return self::SUCCESS;
        }

        try {
            if (! $this->laravel->make(UsageTable::class)->exists()) {
                $this->components->error('The "'.UsageTable::NAME.'" table does not exist. Run: php artisan vendor:publish --tag=sunset-migrations && php artisan migrate');

                return self::FAILURE;
            }

            $written = $this->laravel->make(BufferedUsageWriter::class)->flush();
        } catch (Throwable $throwable) {
            $this->components->error('The buffered counts could not be written, and they were kept for the next run. '.$throwable->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Flushed {$written} usage row(s) to the database.");

        return self::SUCCESS;
    }
}
