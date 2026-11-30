<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Capture;

use Closure;
use DewaldHugo\Sunset\Attributes\WithoutCapture;
use DewaldHugo\Sunset\Enums\SkipReason;
use DewaldHugo\Sunset\Support\WarnOnce;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use Laravel\Ai\Prompts\AgentPrompt;
use ReflectionClass;
use Throwable;

/**
 * Decides whether a run is captured.
 *
 * In order:
 *
 * 1. The sample rate of the agent (`capture.agents.<class>.sample_rate`, else `capture.sample_rate`).
 *    A rate of 0 stops here. Nothing else is read or counted.
 * 2. A random draw against the rate. Most runs are not picked, and that is not counted.
 * 3. Opt-outs: `Sunset::withoutCapture()` and `#[WithoutCapture]` (also on parent classes).
 * 4. The daily cap per agent. It uses an atomic counter in the cache. If the cache store cannot count
 *    atomically across processes, the sampler FAILS CLOSED: it captures nothing and logs one warning.
 *    No cap (`null`) needs no counter.
 */
class Sampler
{
    /**
     * Cache stores that count atomically and are shared by every process and server.
     * Add your own with `capture.atomic_cache_stores`.
     *
     * The `array` store is not here: each PHP process has its own, so a daily cap would never be reached.
     * The `file` store is not here: its counter is not atomic. The `null` store cannot count at all.
     *
     * @var list<class-string>
     */
    public const ATOMIC_STORES = [RedisStore::class, MemcachedStore::class, DatabaseStore::class, DynamoDbStore::class];

    /** @var array<string, bool> */
    private array $optedOut = [];

    private readonly Closure $roll;

    /**
     * @param  Closure|null  $roll  Returns a number from 0 up to, but not including, 1. Tests replace it.
     */
    public function __construct(
        private readonly Config $config,
        private readonly CacheFactory $cache,
        private readonly WarnOnce $warnings,
        ?Closure $roll = null,
    ) {
        $this->roll = $roll ?? static fn (): float => random_int(0, 999_999) / 1_000_000;
    }

    /**
     * Whether any agent can be captured at all. When this is false, capture does no work.
     */
    public function isEnabled(): bool
    {
        if ($this->number('sunset.capture.sample_rate') > 0) {
            return true;
        }

        foreach ($this->agentSettings() as $settings) {
            if (is_array($settings) && is_numeric($settings['sample_rate'] ?? null) && (float) $settings['sample_rate'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decide whether this run is captured.
     */
    public function decide(AgentPrompt $prompt, CaptureState $state): SamplingDecision
    {
        $agent = $prompt->agent::class;
        $rate = $this->rateFor($agent);

        if ($rate <= 0.0 || ($rate < 1.0 && ($this->roll)() >= $rate)) {
            return SamplingDecision::notPicked();
        }

        if ($state->isSuppressed() || $this->isOptedOut($agent)) {
            return SamplingDecision::refused(SkipReason::OptedOut);
        }

        $cap = $this->capFor($agent);

        if ($cap === null) {
            return SamplingDecision::capture();
        }

        $count = $this->countToday($agent);

        if ($count === null) {
            $this->warnings->warn('capture-store', 'Sunset capture is switched off, because the cache store ('.$this->storeName().') cannot count atomically across processes, and the daily cap per agent needs that. Use Redis, Memcached or the database cache, or set capture.max_per_agent_per_day to null. Nothing is captured until then.');

            return SamplingDecision::refused(SkipReason::StoreNotAtomic);
        }

        return $count > $cap ? SamplingDecision::refused(SkipReason::DailyCap) : SamplingDecision::capture();
    }

    /**
     * The sample rate for an agent, from 0 to 1.
     */
    public function rateFor(string $agent): float
    {
        $settings = $this->settingsFor($agent);

        $rate = is_numeric($settings['sample_rate'] ?? null) ? (float) $settings['sample_rate'] : $this->number('sunset.capture.sample_rate');

        return max(0.0, min(1.0, $rate));
    }

    /**
     * The most captures an agent may make in a UTC day, or null for no limit.
     */
    public function capFor(string $agent): ?int
    {
        $settings = $this->settingsFor($agent);

        $cap = array_key_exists('max_per_day', $settings) ? $settings['max_per_day'] : $this->config->get('sunset.capture.max_per_agent_per_day');

        return is_numeric($cap) ? max(0, (int) $cap) : null;
    }

    /**
     * Whether the agent, or one of its parent classes, has `#[WithoutCapture]`.
     */
    public function isOptedOut(string $agent): bool
    {
        if (isset($this->optedOut[$agent])) {
            return $this->optedOut[$agent];
        }

        $classes = class_exists($agent) ? [$agent, ...array_values(class_parents($agent) ?: [])] : [];

        foreach ($classes as $class) {
            if ((new ReflectionClass($class))->getAttributes(WithoutCapture::class) !== []) {
                return $this->optedOut[$agent] = true;
            }
        }

        return $this->optedOut[$agent] = false;
    }

    /**
     * Count one capture for the agent today, and return the new count. Returns null when the cache store cannot count safely.
     */
    private function countToday(string $agent): ?int
    {
        try {
            $store = $this->store();

            if (! $this->isAtomic($store)) {
                return null;
            }

            $key = 'sunset:capture:cap:'.Carbon::now('UTC')->format('Y-m-d').':'.sha1($agent);

            $store->add($key, 0, 172800);
            $count = $store->increment($key);

            return is_int($count) ? $count : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function isAtomic(Repository $store): bool
    {
        $backend = $store->getStore();
        $extra = $this->config->get('sunset.capture.atomic_cache_stores', []);

        foreach ([...self::ATOMIC_STORES, ...(is_array($extra) ? $extra : [])] as $class) {
            if (is_string($class) && $backend instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function store(): Repository
    {
        $name = $this->config->get('sunset.capture.cache_store');

        return $this->cache->store(is_string($name) ? $name : null);
    }

    private function storeName(): string
    {
        $name = $this->config->get('sunset.capture.cache_store') ?? $this->config->get('cache.default');

        return is_string($name) ? $name : 'default';
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsFor(string $agent): array
    {
        foreach ($this->agentSettings() as $class => $settings) {
            if (is_string($class) && is_array($settings) && strcasecmp(ltrim($class, '\\'), $agent) === 0) {
                return $settings;
            }
        }

        return [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function agentSettings(): array
    {
        $agents = $this->config->get('sunset.capture.agents', []);

        return is_array($agents) ? $agents : [];
    }

    private function number(string $key): float
    {
        $value = $this->config->get($key);

        return is_numeric($value) ? (float) $value : 0.0;
    }
}
