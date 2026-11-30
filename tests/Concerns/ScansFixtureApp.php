<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Tests\Concerns;

use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use DewaldHugo\Sunset\Scan\Finding;
use DewaldHugo\Sunset\Scan\ProjectScanner;
use DewaldHugo\Sunset\Scan\ScanOptions;
use DewaldHugo\Sunset\Scan\ScanReport;
use Illuminate\Support\Carbon;

/**
 * Helpers for tests that scan the small fake Laravel app in tests/Fixtures/scan-app.
 *
 * The date is frozen at 2026-11-28 and the catalog is a fixed file, so results never change.
 */
trait ScansFixtureApp
{
    protected function fixtureApp(): string
    {
        return str_replace('\\', '/', $this->fixture('scan-app'));
    }

    /**
     * Point the app at the fixture config and catalog, and freeze the date.
     */
    protected function prepareFixtureApp(string $now = '2026-11-28 12:00:00'): void
    {
        Carbon::setTestNow($now);

        config()->set('ai', require $this->fixture('scan-app/config/ai.php'));
        config()->set('ai-models.summary', 'gpt-4o');
        config()->set('sunset.catalog.litellm.fetch', false);
        config()->set('sunset.catalog.litellm.snapshot_path', $this->fixture('catalog/scan-snapshot.json'));

        app()->forgetInstance(LiteLlmCatalog::class);

        app()->setBasePath($this->fixtureApp());
        app()->useConfigPath($this->fixtureApp().'/config');
    }

    /**
     * @param  list<string>  $paths
     * @param  list<string>  $exclude
     */
    protected function scanFixture(array $paths = ['app', 'routes'], array $exclude = ['vendor', 'node_modules', 'storage', 'tests'], int $warnWithinDays = 30): ScanReport
    {
        $this->prepareFixtureApp();

        return app(ProjectScanner::class)->scan(new ScanOptions(
            basePath: $this->fixtureApp(),
            aiConfigPath: $this->fixtureApp().'/config/ai.php',
            paths: $paths,
            exclude: $exclude,
            warnWithinDays: $warnWithinDays,
            now: Carbon::now(),
        ));
    }

    /**
     * Findings that match every given field. Keys: agent, kind, model, provider, file (a path ending), confidence.
     *
     * @param  array<string, string>  $criteria
     * @return list<Finding>
     */
    protected function findings(ScanReport $report, array $criteria): array
    {
        return array_values(array_filter($report->findings, static function (Finding $finding) use ($criteria): bool {
            $reference = $finding->reference;

            // Calls on an agent also carry the agent's name. Ask for kind "call-site" to see them.
            if (isset($criteria['agent']) && ! isset($criteria['kind']) && $reference->kind->value === 'call-site') {
                return false;
            }

            return (! isset($criteria['agent']) || $reference->agent === 'App\\Ai\\Agents\\'.$criteria['agent'])
                && (! isset($criteria['kind']) || $reference->kind->value === $criteria['kind'])
                && (! isset($criteria['model']) || $reference->model === $criteria['model'])
                && (! isset($criteria['provider']) || $reference->provider === $criteria['provider'])
                && (! isset($criteria['confidence']) || $reference->confidence === $criteria['confidence'])
                && (! isset($criteria['file']) || str_ends_with($reference->file, $criteria['file']));
        }));
    }

    /**
     * The one finding that matches, or a failed assertion.
     *
     * @param  array<string, string>  $criteria
     */
    protected function oneFinding(ScanReport $report, array $criteria): Finding
    {
        $matches = $this->findings($report, $criteria);

        expect($matches)->toHaveCount(1, 'Expected exactly one finding for '.json_encode($criteria).' but found '.count($matches));

        return $matches[0];
    }

    /**
     * The line number of the first line in a fixture file that contains the text.
     */
    protected function lineOf(string $fixturePath, string $needle): int
    {
        foreach (file($this->fixture($fixturePath), FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if (str_contains($line, $needle)) {
                return $number + 1;
            }
        }

        throw new \RuntimeException("[{$needle}] was not found in {$fixturePath}.");
    }
}
