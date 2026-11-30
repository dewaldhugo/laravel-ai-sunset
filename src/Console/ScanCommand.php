<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Console;

use DewaldHugo\Sunset\Enums\RetirementStatus;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use DewaldHugo\Sunset\Scan\Finding;
use DewaldHugo\Sunset\Scan\ProjectScanner;
use DewaldHugo\Sunset\Scan\ScanOptions;
use DewaldHugo\Sunset\Scan\ScanReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Finds every AI model the project uses in code and config, and shows when each one retires.
 *
 * Exit codes: 0 when the scan ran (and nothing is inside the --fail-within window),
 * 1 when a model is retired or retires within the --fail-within window, 2 when the scan could not run.
 */
class ScanCommand extends Command
{
    protected $signature = 'sunset:scan
        {--json : Print the result as JSON and nothing else}
        {--fail-within= : Exit with code 1 if any model is retired or retires within this many days}
        {--include-unknown : Also list models that are not in the catalog or cannot be read from code}
        {--path=* : Search this folder or file instead of the folders in config/sunset.php}';

    protected $description = 'Find the AI models this project uses and show when each one retires';

    public function handle(): int
    {
        $failWithin = $this->failWithin();

        if ($failWithin === false) {
            $this->components->error('The --fail-within option must be a whole number of days, for example --fail-within=30.');

            return 2;
        }

        $json = (bool) $this->option('json');
        $includeUnknown = (bool) $this->option('include-unknown');

        try {
            $report = $this->laravel->make(ProjectScanner::class)->scan(new ScanOptions(
                basePath: base_path(),
                aiConfigPath: config_path('ai.php'),
                paths: $this->paths(),
                exclude: $this->stringList(config('sunset.scan.exclude', [])),
                warnWithinDays: max(0, (int) config('sunset.scan.warn_within_days', 30)),
                now: Carbon::now(),
            ));
        } catch (CatalogException $exception) {
            $this->components->error('The scan could not run. '.$exception->getMessage());

            return 2;
        }

        $exceeded = $failWithin === null ? [] : $report->retiringWithin($failWithin);

        if ($json) {
            return $this->printJson($report, $includeUnknown, $failWithin, $exceeded);
        }

        $this->printTable($report, $includeUnknown);

        if ($exceeded !== []) {
            $this->newLine();
            $this->components->error(count($exceeded).' model reference(s) are retired or retire within '.$failWithin.' days.');

            return 1;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<Finding>  $exceeded
     */
    private function printJson(ScanReport $report, bool $includeUnknown, ?int $failWithin, array $exceeded): int
    {
        $data = $report->toArray($includeUnknown);

        if ($failWithin !== null) {
            $data['fail_within'] = ['days' => $failWithin, 'exceeded' => $exceeded !== [], 'count' => count($exceeded)];
        }

        // Warnings are part of the JSON, so stdout stays a single valid JSON document.
        $this->output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $exceeded === [] ? self::SUCCESS : self::FAILURE;
    }

    private function printTable(ScanReport $report, bool $includeUnknown): void
    {
        foreach ($report->warnings as $warning) {
            $this->components->warn($warning);
        }

        $visible = $report->visible($includeUnknown);

        if ($report->findings === []) {
            $this->components->info('No laravel/ai model references were found in: '.implode(', ', $report->paths).' and config/ai.php.');
        } elseif ($visible === []) {
            $this->components->info('No known models were found.');
        } else {
            $this->table(
                ['Status', 'Location', 'Provider', 'Model', 'Retires', 'Days left', 'Replacement', 'Catalog'],
                array_map(fn (Finding $finding): array => $this->row($finding), $visible),
            );
        }

        $this->explainUnknown($visible);
        $this->footer($report, $includeUnknown);
    }

    /**
     * @return list<string>
     */
    private function row(Finding $finding): array
    {
        $reference = $finding->reference;

        $status = match ($finding->status) {
            RetirementStatus::Retired => '<fg=red>retired</>',
            RetirementStatus::Retiring => '<fg=yellow>retiring</>',
            RetirementStatus::Ok => '<fg=green>ok</>',
            RetirementStatus::Unknown => '<fg=gray>unknown</>',
        };

        $catalog = match (true) {
            $finding->record !== null => $finding->record->source,
            $finding->unknownReason === 'dynamic' => 'cannot be read',
            $finding->unknownReason === 'ambiguous' => 'ambiguous',
            default => 'not in catalog',
        };

        return [
            $status,
            OutputFormatter::escape($reference->location()),
            OutputFormatter::escape($reference->provider ?? '-'),
            OutputFormatter::escape(($reference->model ?? '-').($reference->confidence === 'probable' ? ' *' : '')),
            $finding->record?->deprecationDate?->format('Y-m-d') ?? '-',
            $finding->daysRemaining === null ? '-' : (string) $finding->daysRemaining,
            OutputFormatter::escape($finding->record->suggestedReplacement ?? '-'),
            $catalog,
        ];
    }

    /**
     * @param  list<Finding>  $visible
     */
    private function explainUnknown(array $visible): void
    {
        $unknown = array_filter($visible, static fn (Finding $finding): bool => $finding->status === RetirementStatus::Unknown && $finding->unknownReason !== 'not_in_catalog');

        if ($unknown === []) {
            return;
        }

        $this->newLine();
        $this->line('Why some models are unknown:');

        foreach ($unknown as $finding) {
            $this->line('  '.OutputFormatter::escape($finding->reference->location().' '.$finding->unknownExplanation()));
        }
    }

    private function footer(ScanReport $report, bool $includeUnknown): void
    {
        $this->newLine();
        $this->line(sprintf(
            'Scanned %d PHP files and config/ai.php. Found %d references: %d retired, %d retiring, %d ok, %d unknown.',
            $report->filesScanned,
            count($report->findings),
            $report->count(RetirementStatus::Retired),
            $report->count(RetirementStatus::Retiring),
            $report->count(RetirementStatus::Ok),
            $report->count(RetirementStatus::Unknown),
        ));
        $this->line('Catalog sources, in order: '.implode(', ', $report->catalogSources).'.');

        if ($report->findings !== [] && collect($report->visible($includeUnknown))->contains(static fn (Finding $finding): bool => $finding->reference->confidence === 'probable')) {
            $this->line('* means the call looks like an AI SDK call, but the scan could not prove which class it is called on.');
        }

        $this->newLine();
        $this->line('Blind spots. A static scan only sees model names that are written in code or config.');
        $this->line('  - '.$report->dynamicCount().' reference(s) use a model that cannot be read from the code'.($report->dynamicCount() > 0 && ! $includeUnknown ? ' (list them with --include-unknown)' : '').'.');

        if ($report->nonTextCalls > 0) {
            $this->line('  - '.$report->nonTextCalls.' call(s) to non-text features (embeddings, images, audio and so on) were not checked.');
        }

        $this->line('  - Model names that are built at runtime, read from a database, or passed through variables cannot be found.');
        $this->line(array_key_exists('sunset:usage', Artisan::all())
            ? 'To see the models your app really uses, run: php artisan sunset:usage'
            : 'Runtime tracking, which shows the models your app really uses, is planned for a later release.');
    }

    /**
     * @return int|null|false The number of days, null when the option is not set, or false when it is invalid.
     */
    private function failWithin(): int|null|false
    {
        $value = $this->option('fail-within');

        if ($value === null) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : false;
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $given = $this->stringList($this->option('path'));

        return $given !== [] ? $given : $this->stringList(config('sunset.scan.paths', ['app']));
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== '')) : [];
    }
}
