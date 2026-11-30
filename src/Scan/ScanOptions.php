<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Scan;

use Carbon\CarbonInterface;

/**
 * The settings for one scan.
 */
final readonly class ScanOptions
{
    /**
     * @param  string  $basePath  The project root.
     * @param  string  $aiConfigPath  The full path of `config/ai.php`.
     * @param  list<string>  $paths  Folders to search, relative to the project root.
     * @param  list<string>  $exclude  Folder names, or paths relative to the project root, to skip.
     * @param  int  $warnWithinDays  The size of the "retiring" window, in days.
     * @param  CarbonInterface  $now  The moment the scan counts days from.
     */
    public function __construct(
        public string $basePath,
        public string $aiConfigPath,
        public array $paths,
        public array $exclude,
        public int $warnWithinDays,
        public CarbonInterface $now,
    ) {}
}
