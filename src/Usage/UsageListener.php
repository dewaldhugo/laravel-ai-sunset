<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Turns laravel/ai events into usage counts.
 *
 * - `AgentPrompted` and `AgentStreamed` (a separate event that the dispatcher does not
 *   match to its parent) count a completed request.
 * - `AgentFailed` counts the final failure of a run.
 * - `AgentFailedOver` counts a failed attempt that was passed on to the next provider.
 *
 * Only the day, provider, model, agent class and a count are kept. The prompt, the
 * response text and tool data are never read. This class never throws: a problem is
 * logged once and the app carries on.
 */
class UsageListener
{
    /** @var array<string, true> */
    private array $warned = [];

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
        private readonly UsageTable $table,
        private readonly ModelNotFoundClassifier $classifier,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A request completed. Also handles streamed requests, which fire `AgentStreamed`.
     */
    public function handleCompleted(AgentPrompted $event): void
    {
        $this->guard(function () use ($event): void {
            $this->record(UsageEvent::make(
                day: $this->today(),
                provider: $event->prompt->provider->name(),
                model: $event->prompt->model,
                resolvedModel: $event->response->meta->model,
                agent: $event->prompt->agent::class,
                requests: 1,
            ));
        });
    }

    /**
     * A run failed for good.
     */
    public function handleFailed(AgentFailed $event): void
    {
        $this->guard(function () use ($event): void {
            $this->recordFailure(
                $event->prompt->provider->name(),
                $event->prompt->model,
                $event->prompt->agent::class,
                $event->exception,
            );
        });
    }

    /**
     * An attempt failed, and the SDK moved on to the next provider.
     */
    public function handleFailedOver(AgentFailedOver $event): void
    {
        $this->guard(function () use ($event): void {
            $this->recordFailure($event->provider->name(), $event->model, $event->agent::class, $event->exception);
        });
    }

    private function recordFailure(string $provider, string $model, string $agent, Throwable $exception): void
    {
        $this->record(UsageEvent::make(
            day: $this->today(),
            provider: $provider,
            model: $model,
            resolvedModel: null,
            agent: $agent,
            failures: 1,
            notFoundFailures: $this->classifier->isModelNotFound($exception) ? 1 : 0,
        ));
    }

    /**
     * Hand the count to the writer. In direct mode the write waits until the response is sent, and it
     * runs after failed requests, jobs and commands too (`always()`), so a failure is never lost.
     */
    private function record(UsageEvent $usage): void
    {
        if ($this->config->get('sunset.usage.enabled', true) !== true) {
            return;
        }

        $direct = $this->config->get('sunset.usage.mode', 'direct') !== 'buffered';

        if ($direct && $this->config->get('sunset.usage.defer', true) === true) {
            defer(fn () => $this->write($usage))->always();

            return;
        }

        $this->write($usage);
    }

    private function write(UsageEvent $usage): void
    {
        $this->guard(function () use ($usage): void {
            $buffered = $this->config->get('sunset.usage.mode', 'direct') === 'buffered';

            if (! $buffered && ! $this->table->exists()) {
                $this->warnOnce('table', 'Sunset usage tracking is on, but the "'.UsageTable::NAME.'" table does not exist, so nothing is recorded. Run: php artisan vendor:publish --tag=sunset-migrations && php artisan migrate. Or turn tracking off with SUNSET_USAGE_ENABLED=false.');

                return;
            }

            $this->container->make(UsageWriter::class)->write($usage);
        });
    }

    /**
     * Run a callback and never let an error out.
     *
     * @param  callable(): void  $callback
     */
    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $throwable) {
            $this->warnOnce('error:'.$throwable::class, 'Sunset could not record model usage: '.$throwable->getMessage());
        }
    }

    private function warnOnce(string $key, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }

        $this->warned[$key] = true;
        $this->logger->warning($message);
    }

    private function today(): string
    {
        return Carbon::now('UTC')->format('Y-m-d');
    }
}
