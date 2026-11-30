<?php

declare(strict_types=1);

namespace DewaldHugo\Sunset\Usage;

use Illuminate\Support\Str;

/**
 * A count of requests for one model on one day. It holds no prompt or response data.
 *
 * Two events with the same day, provider, model, resolved model and agent have the
 * same key hash, and are added together in one table row.
 */
final readonly class UsageEvent
{
    /**
     * @param  string  $day  The UTC date as `YYYY-MM-DD`.
     * @param  string  $model  The model as requested.
     * @param  string|null  $resolvedModel  The model the provider reported, when it differs from the requested one.
     * @param  string|null  $agent  The agent class name.
     * @param  int  $requests  Requests that completed.
     * @param  int  $failures  Attempts that failed.
     * @param  int  $notFoundFailures  Failures that clearly mean the model is unknown or retired. Always part of `$failures`.
     */
    public function __construct(
        public string $day,
        public string $provider,
        public string $model,
        public ?string $resolvedModel,
        public ?string $agent,
        public int $requests = 0,
        public int $failures = 0,
        public int $notFoundFailures = 0,
    ) {}

    /**
     * Build an event. Long values are cut to fit the table, and a resolved model that equals the requested model is dropped.
     */
    public static function make(
        string $day,
        string $provider,
        string $model,
        ?string $resolvedModel,
        ?string $agent,
        int $requests = 0,
        int $failures = 0,
        int $notFoundFailures = 0,
    ): self {
        $model = Str::limit($model, 255, '');
        $resolved = $resolvedModel === null || $resolvedModel === '' || strcasecmp($resolvedModel, $model) === 0
            ? null
            : Str::limit($resolvedModel, 255, '');

        return new self(
            $day,
            Str::limit($provider, 64, ''),
            $model,
            $resolved,
            $agent === null || $agent === '' ? null : Str::limit($agent, 255, ''),
            $requests,
            $failures,
            $notFoundFailures,
        );
    }

    /**
     * The unique key of the table row: a hash of the day, provider, model, resolved model and agent.
     */
    public function keyHash(): string
    {
        return sha1(implode("\0", [$this->day, $this->provider, $this->model, $this->resolvedModel ?? '', $this->agent ?? '']));
    }

    /**
     * The same key, with different counts.
     */
    public function withCounts(int $requests, int $failures, int $notFoundFailures): self
    {
        return new self($this->day, $this->provider, $this->model, $this->resolvedModel, $this->agent, $requests, $failures, $notFoundFailures);
    }

    /**
     * The counts that are above zero, by table column.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return array_filter([
            'requests' => $this->requests,
            'failures' => $this->failures,
            'not_found_failures' => $this->notFoundFailures,
        ], static fn (int $count): bool => $count > 0);
    }

    /**
     * The facts that identify the row, without counts.
     *
     * @return array{day: string, provider: string, model: string, resolved_model: string|null, agent: string|null}
     */
    public function identity(): array
    {
        return [
            'day' => $this->day,
            'provider' => $this->provider,
            'model' => $this->model,
            'resolved_model' => $this->resolvedModel,
            'agent' => $this->agent,
        ];
    }
}
