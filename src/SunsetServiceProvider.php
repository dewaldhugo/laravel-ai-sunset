<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset;

use DewaldHugo\Sunset\Capture\CaptureKeys;
use DewaldHugo\Sunset\Capture\CaptureListener;
use DewaldHugo\Sunset\Capture\CaptureRecorder;
use DewaldHugo\Sunset\Capture\CaptureState;
use DewaldHugo\Sunset\Capture\CaptureTable;
use DewaldHugo\Sunset\Capture\Sampler;
use DewaldHugo\Sunset\Capture\SkipRecorder;
use DewaldHugo\Sunset\Capture\SkipTable;
use DewaldHugo\Sunset\Capture\SnapshotBuilder;
use DewaldHugo\Sunset\Capture\Truncator;
use DewaldHugo\Sunset\Catalog\ChainCatalog;
use DewaldHugo\Sunset\Catalog\ConfigOverrideCatalog;
use DewaldHugo\Sunset\Catalog\LiteLlmCatalog;
use DewaldHugo\Sunset\Catalog\LiteLlmMapper;
use DewaldHugo\Sunset\Catalog\ModelIdNormalizer;
use DewaldHugo\Sunset\Catalog\ProviderMap;
use DewaldHugo\Sunset\Console\CapturesCommand;
use DewaldHugo\Sunset\Console\FlushUsageCommand;
use DewaldHugo\Sunset\Console\ForgetCommand;
use DewaldHugo\Sunset\Console\PruneCommand;
use DewaldHugo\Sunset\Console\RefreshCatalogCommand;
use DewaldHugo\Sunset\Console\ScanCommand;
use DewaldHugo\Sunset\Console\UsageCommand;
use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Contracts\Redactor;
use DewaldHugo\Sunset\Exceptions\CaptureException;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use DewaldHugo\Sunset\Redaction\RedactionPipeline;
use DewaldHugo\Sunset\Support\WarnOnce;
use DewaldHugo\Sunset\Usage\BufferedUsageWriter;
use DewaldHugo\Sunset\Usage\DirectUsageWriter;
use DewaldHugo\Sunset\Usage\ModelNotFoundClassifier;
use DewaldHugo\Sunset\Usage\UsageListener;
use DewaldHugo\Sunset\Usage\UsageTable;
use DewaldHugo\Sunset\Usage\UsageWriter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StreamingAgent;
use Psr\Log\LoggerInterface;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Registers Sunset's config, commands and catalog services with Laravel.
 */
class SunsetServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('sunset')
            ->hasConfigFile()
            ->hasMigrations(['create_sunset_model_usage_table', 'create_sunset_captures_table'])
            ->hasCommands([
                RefreshCatalogCommand::class,
                ScanCommand::class,
                UsageCommand::class,
                FlushUsageCommand::class,
                PruneCommand::class,
                CapturesCommand::class,
                ForgetCommand::class,
            ]);
    }

    public function packageBooted(): void
    {
        // AgentStreamed extends AgentPrompted, but Laravel matches events by exact class name, so both are listed.
        Event::listen(AgentPrompted::class, [UsageListener::class, 'handleCompleted']);
        Event::listen(AgentStreamed::class, [UsageListener::class, 'handleCompleted']);
        Event::listen(AgentFailed::class, [UsageListener::class, 'handleFailed']);
        Event::listen(AgentFailedOver::class, [UsageListener::class, 'handleFailedOver']);

        // Capture. PromptingAgent and StreamingAgent, and AgentPrompted and AgentStreamed, are separate classes.
        Event::listen(PromptingAgent::class, [CaptureListener::class, 'handleStarting']);
        Event::listen(StreamingAgent::class, [CaptureListener::class, 'handleStarting']);
        Event::listen(StartingStep::class, [CaptureListener::class, 'handleStep']);
        Event::listen(AgentPrompted::class, [CaptureListener::class, 'handleCompleted']);
        Event::listen(AgentStreamed::class, [CaptureListener::class, 'handleCompleted']);
        Event::listen(AgentFailed::class, [CaptureListener::class, 'handleFailed']);
    }

    public function packageRegistered(): void
    {
        $this->registerCapture();

        $this->app->singleton(UsageTable::class);
        $this->app->singleton(ModelNotFoundClassifier::class);
        $this->app->singleton(DirectUsageWriter::class);
        $this->app->singleton(BufferedUsageWriter::class);
        $this->app->singleton(UsageListener::class);

        $this->app->singleton(UsageWriter::class, fn (Application $app): UsageWriter => config('sunset.usage.mode') === 'buffered'
            ? $app->make(BufferedUsageWriter::class)
            : $app->make(DirectUsageWriter::class));

        $this->app->singleton(ProviderMap::class);
        $this->app->singleton(ModelIdNormalizer::class);
        $this->app->singleton(LiteLlmMapper::class);

        $this->app->singleton(ConfigOverrideCatalog::class, fn (Application $app): ConfigOverrideCatalog => new ConfigOverrideCatalog(
            $app->make(ModelIdNormalizer::class),
            (array) config('sunset.catalog.overrides', []),
        ));

        $this->app->singleton(LiteLlmCatalog::class, fn (Application $app): LiteLlmCatalog => new LiteLlmCatalog(
            $app->make(HttpFactory::class),
            $app->make(CacheFactory::class),
            $app->make(LiteLlmMapper::class),
            $app->make(LoggerInterface::class),
            $this->litellmConfig(),
        ));

        $this->app->singleton(ChainCatalog::class, fn (Application $app): ChainCatalog => new ChainCatalog(
            $this->chainSources($app),
        ));

        $this->app->alias(ChainCatalog::class, CatalogSource::class);
    }

    /**
     * Register the services of capture.
     *
     * CaptureState is SCOPED: Laravel makes a new one for each request (also under Octane) and for each queue job.
     * Nothing long-lived may keep it. The listener asks the container for it every time.
     */
    private function registerCapture(): void
    {
        $this->app->singleton(WarnOnce::class);
        $this->app->singleton(CaptureKeys::class);
        $this->app->singleton(CaptureTable::class);
        $this->app->singleton(SkipTable::class);
        $this->app->singleton(SkipRecorder::class);
        $this->app->singleton(Truncator::class);
        $this->app->singleton(SnapshotBuilder::class);
        $this->app->singleton(Sampler::class);
        $this->app->singleton(CaptureRecorder::class);
        $this->app->singleton(CaptureListener::class);
        $this->app->singleton(Sunset::class);
        $this->app->scoped(CaptureState::class);

        $this->app->singleton(RedactionPipeline::class, function (Application $app): RedactionPipeline {
            $redactors = [];

            foreach ((array) config('sunset.capture.redactors', []) as $class) {
                $redactor = is_string($class) ? $app->make($class) : null;

                if (! $redactor instanceof Redactor) {
                    throw new CaptureException('sunset.capture.redactors may only contain names of classes that implement '.Redactor::class.'.');
                }

                $redactors[] = $redactor;
            }

            $keys = array_values(array_filter((array) config('sunset.capture.redact_keys', []), 'is_string'));

            return new RedactionPipeline($redactors, $keys);
        });
    }

    /**
     * Build the list of sources named in `sunset.catalog.chain`.
     *
     * @return list<CatalogSource>
     *
     * @throws CatalogException When an entry is not "config", "litellm" or a CatalogSource class.
     */
    private function chainSources(Application $app): array
    {
        $sources = [];

        foreach ((array) config('sunset.catalog.chain', ['config', 'litellm']) as $entry) {
            $source = match (true) {
                $entry === 'config' => $app->make(ConfigOverrideCatalog::class),
                $entry === 'litellm' => $app->make(LiteLlmCatalog::class),
                is_string($entry) && is_a($entry, CatalogSource::class, true) => $app->make($entry),
                default => throw new CatalogException('sunset.catalog.chain may only contain "config", "litellm" or the name of a class that implements '.CatalogSource::class.'.'),
            };

            $sources[] = $source;
        }

        return $sources;
    }

    /**
     * @return array{fetch: bool, url: string, cache_store: string|null, cache_ttl: int, timeout: int, failure_backoff: int, snapshot_path: string|null}
     */
    private function litellmConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('sunset.catalog.litellm', []);

        $store = $config['cache_store'] ?? null;
        $snapshot = $config['snapshot_path'] ?? null;

        return [
            'fetch' => (bool) ($config['fetch'] ?? true),
            'url' => is_string($config['url'] ?? null) ? $config['url'] : 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json',
            'cache_store' => is_string($store) ? $store : null,
            'cache_ttl' => is_numeric($config['cache_ttl'] ?? null) ? (int) $config['cache_ttl'] : 86400,
            'timeout' => is_numeric($config['timeout'] ?? null) ? (int) $config['timeout'] : 10,
            'failure_backoff' => is_numeric($config['failure_backoff'] ?? null) ? (int) $config['failure_backoff'] : 300,
            'snapshot_path' => is_string($snapshot) ? $snapshot : null,
        ];
    }
}
