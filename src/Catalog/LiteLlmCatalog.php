<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Catalog;

use DewaldHugo\Sunset\Contracts\CatalogSource;
use DewaldHugo\Sunset\Exceptions\CatalogException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Model data from LiteLLM's public price and deprecation list.
 *
 * Load order: the cache, then a fresh download, then the snapshot bundled with
 * this package. A failed download is logged once and never throws, so a scan
 * still works without network access. The only request this class ever makes is
 * a GET for the public JSON file. It sends no data about your app.
 */
final class LiteLlmCatalog implements CatalogSource
{
    /** The cache key that holds the trimmed catalog. */
    public const CACHE_KEY = 'sunset:catalog:litellm';

    /** The cache key that marks a recent failed download, to avoid retrying on every call. */
    public const FAILURE_KEY = 'sunset:catalog:litellm:failed';

    /** Where the data came from: "cache", "network" or "snapshot". Null until loaded. */
    private ?string $loadedFrom = null;

    private ?ModelIndex $index = null;

    /**
     * @param  array{fetch: bool, url: string, cache_store: string|null, cache_ttl: int, timeout: int, failure_backoff: int, snapshot_path: string|null}  $config
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly CacheFactory $cache,
        private readonly LiteLlmMapper $mapper,
        private readonly LoggerInterface $logger,
        private readonly array $config,
    ) {}

    public function name(): string
    {
        return LiteLlmMapper::SOURCE;
    }

    public function resolve(string $provider, string $modelId): ModelResolution
    {
        return $this->index()->resolve($provider, $modelId);
    }

    /**
     * Where the catalog data was read from: "cache", "network" or "snapshot".
     */
    public function loadedFrom(): string
    {
        $this->index();

        return $this->loadedFrom ?? 'snapshot';
    }

    /**
     * Download the list now, replace the cached copy, and return how many text models it holds.
     *
     * @throws CatalogException When fetching is disabled or the download fails.
     */
    public function refresh(): int
    {
        if (! $this->config['fetch']) {
            throw new CatalogException('Fetching is turned off (sunset.catalog.litellm.fetch is false). The bundled snapshot is in use.');
        }

        $trimmed = $this->download();

        $this->remember($trimmed);
        $this->index = null;
        $this->loadedFrom = null;

        return count($trimmed);
    }

    private function index(): ModelIndex
    {
        return $this->index ??= $this->mapper->index($this->load());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function load(): array
    {
        $cached = $this->cacheGet(self::CACHE_KEY);

        if (is_array($cached) && $cached !== []) {
            $this->loadedFrom = 'cache';

            /** @var array<string, array<string, mixed>> $cached */
            return $cached;
        }

        if ($this->config['fetch'] && ! $this->cacheHas(self::FAILURE_KEY)) {
            try {
                $trimmed = $this->download();
                $this->remember($trimmed);
                $this->loadedFrom = 'network';

                return $trimmed;
            } catch (CatalogException $exception) {
                $this->logger->warning('Sunset could not download the LiteLLM catalog. Using the bundled snapshot. '.$exception->getMessage());
                $this->cachePut(self::FAILURE_KEY, true, $this->config['failure_backoff']);
            }
        }

        $this->loadedFrom = 'snapshot';

        return $this->snapshot();
    }

    /**
     * @return array<string, array<string, mixed>>
     *
     * @throws CatalogException
     */
    private function download(): array
    {
        try {
            $response = $this->http
                ->timeout($this->config['timeout'])
                ->withUserAgent('laravel-ai-sunset')
                ->acceptJson()
                ->get($this->config['url']);
        } catch (ConnectionException $exception) {
            throw new CatalogException('The request failed: '.$exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new CatalogException('The server answered with HTTP status '.$response->status().'.');
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new CatalogException('The response was not valid JSON.');
        }

        $trimmed = $this->mapper->trim($json);

        if ($trimmed === []) {
            throw new CatalogException('The response did not contain any text models.');
        }

        return $trimmed;
    }

    /**
     * @return array<string, array<string, mixed>>
     *
     * @throws CatalogException
     */
    private function snapshot(): array
    {
        $path = $this->config['snapshot_path'] ?? dirname(__DIR__, 2).'/resources/catalog/litellm-snapshot.json';
        $body = is_file($path) ? file_get_contents($path) : false;

        if ($body === false) {
            throw new CatalogException("The catalog snapshot [{$path}] could not be read.");
        }

        return $this->mapper->decodeSnapshot($body);
    }

    /**
     * @param  array<string, array<string, mixed>>  $trimmed
     */
    private function remember(array $trimmed): void
    {
        $this->cachePut(self::CACHE_KEY, $trimmed, $this->config['cache_ttl']);
        $this->cacheForget(self::FAILURE_KEY);
    }

    private function store(): CacheRepository
    {
        return $this->cache->store($this->config['cache_store']);
    }

    /**
     * Cache problems (for example a missing cache table) must never break a scan, so they count as a miss.
     */
    private function cacheGet(string $key): mixed
    {
        try {
            return $this->store()->get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function cacheHas(string $key): bool
    {
        try {
            return $this->store()->has($key);
        } catch (Throwable) {
            return false;
        }
    }

    private function cachePut(string $key, mixed $value, int $seconds): void
    {
        try {
            $this->store()->put($key, $value, $seconds);
        } catch (Throwable) {
            // A cache that cannot be written only means we download again next time.
        }
    }

    private function cacheForget(string $key): void
    {
        try {
            $this->store()->forget($key);
        } catch (Throwable) {
            // Nothing to do.
        }
    }
}
